import math
from typing import Any, Protocol

from app.core.config import Settings
from app.core.errors import AppError, RetrievalError
from app.core.logging import get_logger
from app.llm.limits import CallLimiter

log = get_logger("embeddings")


class Embedder(Protocol):
    async def embed_documents(self, texts: list[str]) -> list[list[float]]: ...

    async def embed_query(self, text: str) -> list[float]: ...


class OpenAIEmbedder:
    """No fallback vectors: if embedding fails the operation fails, rather than
    silently indexing meaningless vectors that make retrieval look like it works."""

    def __init__(self, settings: Settings, limiter: CallLimiter):
        from langchain_openai import OpenAIEmbeddings

        self._limiter = limiter
        self._emb = OpenAIEmbeddings(
            model=settings.embedding_model,
            api_key=settings.OPENAI_API_KEY,
            dimensions=settings.embedding_dim,
            max_retries=settings.LLM_MAX_RETRIES,
            request_timeout=settings.LLM_TIMEOUT_SECONDS,
        )

    async def embed_documents(self, texts: list[str]) -> list[list[float]]:
        return await _guard(self._limiter, "embed", len(texts), lambda: self._emb.aembed_documents(texts))

    async def embed_query(self, text: str) -> list[float]:
        return await _guard(self._limiter, "embed", 1, lambda: self._emb.aembed_query(text))


class GeminiEmbedder:
    """gemini-embedding-001 through the OpenAI-compatible endpoint.

    The model returns 3072 dimensions; it is trained (Matryoshka) so that a prefix is a valid smaller
    embedding once re-normalised. We keep the first EMBEDDING_DIM values (default 768) and L2-normalise,
    which is what Google documents for reduced dimensions and keeps the Qdrant collection small.
    """

    def __init__(self, settings: Settings, limiter: CallLimiter, client: Any | None = None):
        if client is None:
            from openai import AsyncOpenAI

            client = AsyncOpenAI(
                api_key=settings.GEMINI_API_KEY, base_url=settings.GEMINI_BASE_URL,
                timeout=settings.LLM_TIMEOUT_SECONDS, max_retries=settings.LLM_MAX_RETRIES,
            )
        self._client = client
        self._limiter = limiter
        self._model = settings.embedding_model
        self._dim = settings.embedding_dim

    def _fit(self, vector: list[float]) -> list[float]:
        if len(vector) < self._dim:
            raise RetrievalError("The embedding model returned fewer dimensions than EMBEDDING_DIM.")
        cut = vector[: self._dim]
        norm = math.sqrt(sum(x * x for x in cut)) or 1.0
        return [x / norm for x in cut]

    async def _embed(self, texts: list[str]) -> list[list[float]]:
        response = await self._client.embeddings.create(model=self._model, input=texts)
        rows = sorted(response.data, key=lambda d: d.index)
        return [self._fit(list(r.embedding)) for r in rows]

    async def embed_documents(self, texts: list[str]) -> list[list[float]]:
        return await _guard(self._limiter, "embed", len(texts), lambda: self._embed(texts))

    async def embed_query(self, text: str) -> list[float]:
        vectors = await _guard(self._limiter, "embed", 1, lambda: self._embed([text]))
        return vectors[0]


class UnconfiguredEmbedder:
    def __init__(self, key_name: str):
        self._key_name = key_name

    async def embed_documents(self, texts):
        raise RetrievalError(f"Embeddings are not configured ({self._key_name} is missing).")

    async def embed_query(self, text):
        raise RetrievalError(f"Embeddings are not configured ({self._key_name} is missing).")


async def _guard(limiter: CallLimiter, task: str, count: int, call):
    try:
        return await limiter.run(task, call)
    except AppError:
        raise  # llm_rate_limited / retrieval_error keep their own code
    except Exception as exc:
        log.error("embed_failed", extra={"error_type": type(exc).__name__, "count": count})
        raise RetrievalError("Embedding request failed.") from exc
