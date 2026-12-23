"""The single place that talks to the chat model.

Pipelines depend on the `StructuredLLM` protocol, not on a provider, so the provider can change
(LLM_PROVIDER=gemini|openai) or be replaced by a test double without touching any pipeline.

Every call goes through the shared `CallLimiter`: bounded concurrency and 429 backoff, ending in the
typed `llm_rate_limited` error.
"""

import asyncio
import json
import time
from typing import Any, Protocol, TypeVar

from langchain_core.messages import HumanMessage, SystemMessage
from pydantic import BaseModel, ValidationError

from app.core.config import Settings
from app.core.errors import AppError, LLMError, LLMNotConfigured, LLMOutputInvalid
from app.core.logging import get_logger
from app.llm.limits import CallLimiter, is_rate_limit
from app.llm.schema import gemini_schema
from app.schemas.common import Meta

T = TypeVar("T", bound=BaseModel)
log = get_logger("llm")


class StructuredLLM(Protocol):
    async def structured(
        self, schema: type[T], *, task: str, prompt_version: str, system: str, user: str
    ) -> tuple[T, Meta]: ...


def _log_call(task: str, model: str, meta: Meta) -> None:
    log.info("llm_call", extra={
        "task": task, "model": model, "latency_ms": meta.latency_ms, "input_tokens": meta.input_tokens,
        "output_tokens": meta.output_tokens, "prompt_version": meta.prompt_version,
    })


class UnconfiguredLLM:
    """Used when the chosen provider's key is missing: the engine still starts and says why."""

    def __init__(self, key_name: str):
        self._key_name = key_name

    async def structured(self, schema, *, task, prompt_version, system, user):
        raise LLMNotConfigured(f"The language model is not configured ({self._key_name} is missing).")


class OpenAIGateway:
    def __init__(self, settings: Settings, limiter: CallLimiter, chat: Any | None = None):
        if chat is None:
            from langchain_openai import ChatOpenAI

            chat = ChatOpenAI(
                model=settings.llm_model,
                api_key=settings.OPENAI_API_KEY,
                timeout=settings.LLM_TIMEOUT_SECONDS,
                max_retries=settings.LLM_MAX_RETRIES,
                temperature=settings.LLM_TEMPERATURE,
            )
        self._model = settings.llm_model
        self._limiter = limiter
        self._chat = chat

    async def structured(
        self, schema: type[T], *, task: str, prompt_version: str, system: str, user: str
    ) -> tuple[T, Meta]:
        runnable = self._chat.with_structured_output(schema, method="json_schema", strict=True, include_raw=True)
        started = time.monotonic()

        async def call():
            return await runnable.ainvoke([SystemMessage(content=system), HumanMessage(content=user)])

        try:
            result = await self._limiter.run(task, call)
        except AppError:
            raise
        except Exception as exc:  # provider/network/timeout; message may echo prompt, so log type only
            log.error("llm_call_failed", extra={"task": task, "error_type": type(exc).__name__})
            raise LLMError() from exc

        latency_ms = int((time.monotonic() - started) * 1000)
        parsed = result.get("parsed")
        if parsed is None:
            log.error("llm_output_invalid", extra={"task": task, "latency_ms": latency_ms})
            raise LLMOutputInvalid()

        usage = getattr(result.get("raw"), "usage_metadata", None) or {}
        meta = Meta(model=self._model, input_tokens=usage.get("input_tokens"), output_tokens=usage.get("output_tokens"),
                    latency_ms=latency_ms, prompt_version=prompt_version)
        _log_call(task, self._model, meta)
        return parsed, meta


class GeminiGateway:
    """Gemini through its OpenAI-compatible endpoint (openai SDK, `response_format=json_schema`).

    The schema sent is the Gemini-safe rewrite of the Pydantic model (app/llm/schema.py); the answer is
    validated against the Pydantic model itself, so a malformed answer is `llm_output_invalid`, never data.
    """

    def __init__(self, settings: Settings, limiter: CallLimiter, client: Any | None = None):
        if client is None:
            from openai import AsyncOpenAI

            # 429s are retried by CallLimiter; the SDK only retries connection errors and 5xx.
            client = AsyncOpenAI(
                api_key=settings.GEMINI_API_KEY, base_url=settings.GEMINI_BASE_URL,
                timeout=settings.LLM_TIMEOUT_SECONDS, max_retries=settings.LLM_MAX_RETRIES,
            )
        self._model = settings.llm_model
        self._temperature = settings.LLM_TEMPERATURE
        self._limiter = limiter
        self._client = client
        self._schemas: dict[type[BaseModel], dict] = {}

    def _schema_for(self, schema: type[BaseModel]) -> dict:
        if schema not in self._schemas:
            self._schemas[schema] = gemini_schema(schema)
        return self._schemas[schema]

    async def structured(
        self, schema: type[T], *, task: str, prompt_version: str, system: str, user: str
    ) -> tuple[T, Meta]:
        response_format = {"type": "json_schema", "json_schema": {"name": schema.__name__, "schema": self._schema_for(schema)}}
        started = time.monotonic()

        async def call():
            return await self._client.chat.completions.create(
                model=self._model,
                messages=[{"role": "system", "content": system}, {"role": "user", "content": user}],
                response_format=response_format,
                temperature=self._temperature,
            )

        try:
            response = await self._limiter.run(task, call)
        except AppError:
            raise
        except Exception as exc:
            log.error("llm_call_failed", extra={"task": task, "error_type": type(exc).__name__})
            raise LLMError() from exc

        latency_ms = int((time.monotonic() - started) * 1000)
        try:
            content = response.choices[0].message.content or ""
            parsed = schema.model_validate(json.loads(_strip_fences(content)))
        except (ValidationError, ValueError, IndexError, AttributeError, TypeError):
            log.error("llm_output_invalid", extra={"task": task, "latency_ms": latency_ms})
            raise LLMOutputInvalid() from None

        usage = getattr(response, "usage", None)
        meta = Meta(
            model=self._model,
            input_tokens=getattr(usage, "prompt_tokens", None),
            output_tokens=getattr(usage, "completion_tokens", None),
            latency_ms=latency_ms,
            prompt_version=prompt_version,
        )
        _log_call(task, self._model, meta)
        return parsed, meta

    async def available_models(self) -> list[str]:
        page = await self._client.models.list()
        return [m.id.removeprefix("models/") for m in getattr(page, "data", [])]


def _strip_fences(text: str) -> str:
    text = text.strip()
    if text.startswith("```"):
        text = text.split("\n", 1)[1] if "\n" in text else ""
        text = text.rsplit("```", 1)[0]
    return text.strip()


async def check_model_available(gateway: Any, model: str, timeout: float = 10.0) -> bool | None:
    """Startup check: warn (never fail) when the configured model is not offered by the provider.
    Returns True/False, or None when the list could not be fetched."""
    lister = getattr(gateway, "available_models", None)
    if lister is None:
        return None
    try:
        models = await asyncio.wait_for(lister(), timeout)
    except Exception as exc:
        log.warning("llm_model_check_skipped", extra={"error_type": type(exc).__name__, "rate_limited": is_rate_limit(exc)})
        return None
    if model.removeprefix("models/") in models:
        log.info("llm_model_ok", extra={"model": model})
        return True
    log.warning(
        "llm_model_not_found",
        extra={"model": model, "available_models": sorted(m for m in models if "gemini" in m or "gpt" in m)[:40]},
    )
    return False
