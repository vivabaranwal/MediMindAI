"""Free-tier protection shared by every model call (chat and embeddings).

- At most LLM_MAX_CONCURRENCY calls run at once (an asyncio semaphore).
- A 429 from the provider is retried with exponential backoff, up to LLM_RATE_LIMIT_RETRIES times.
- After that the call fails with the typed `llm_rate_limited` error (HTTP 503), which Laravel and the UI
  turn into "The AI is busy on the free tier. Please try again in a minute."
"""

import asyncio
from collections.abc import Awaitable, Callable
from typing import TypeVar

from app.core.config import Settings
from app.core.errors import LLMRateLimited
from app.core.logging import get_logger

T = TypeVar("T")
log = get_logger("llm.limits")


def is_rate_limit(exc: BaseException) -> bool:
    """True for a provider 429, whichever SDK raised it."""
    for candidate in (exc, getattr(exc, "__cause__", None)):
        if candidate is None:
            continue
        if type(candidate).__name__ in {"RateLimitError", "ResourceExhausted"}:
            return True
        if getattr(candidate, "status_code", None) == 429 or getattr(candidate, "code", None) == 429:
            return True
        response = getattr(candidate, "response", None)
        if getattr(response, "status_code", None) == 429:
            return True
    return False


class CallLimiter:
    def __init__(self, settings: Settings, *, sleep: Callable[[float], Awaitable[None]] = asyncio.sleep):
        self._semaphore = asyncio.Semaphore(settings.LLM_MAX_CONCURRENCY)
        self._retries = settings.LLM_RATE_LIMIT_RETRIES
        self._backoff = settings.LLM_RATE_LIMIT_BACKOFF_SECONDS
        self._sleep = sleep
        self.max_concurrency = settings.LLM_MAX_CONCURRENCY

    async def run(self, task: str, call: Callable[[], Awaitable[T]]) -> T:
        attempt = 0
        while True:
            async with self._semaphore:
                try:
                    return await call()
                except Exception as exc:
                    if not is_rate_limit(exc):
                        raise
                    if attempt >= self._retries:
                        log.warning("llm_rate_limited", extra={"task": task, "attempts": attempt + 1})
                        raise LLMRateLimited() from exc
            # Sleep outside the semaphore so a waiting retry doesn't block other callers.
            delay = self._backoff * (2 ** attempt)
            attempt += 1
            log.info("llm_rate_limit_retry", extra={"task": task, "attempt": attempt, "delay_s": delay})
            await self._sleep(delay)
