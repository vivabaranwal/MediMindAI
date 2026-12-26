from functools import lru_cache
from typing import Literal

from pydantic import Field, PrivateAttr, ValidationError, field_validator
from pydantic_settings import BaseSettings, SettingsConfigDict

# Values that have appeared in this repo's history or docs. Never acceptable.
_WEAK_SECRETS = {"super-secret-token", "secret", "changeme", "password", "mock-key"}

# Secrets that may be absent: the service then starts in a degraded mode and says so on /health
# instead of crash-looping on a free host. A *placeholder* value is still refused (see below).
SECRET_FIELDS = ("INTERNAL_API_SECRET", "GEMINI_API_KEY", "OPENAI_API_KEY", "QDRANT_API_KEY")

_PROVIDER_DEFAULTS = {
    "gemini": {"llm": "gemini-3.5-flash-lite", "embedding": "gemini-embedding-001", "dim": 768},
    "openai": {"llm": "gpt-4o-mini", "embedding": "text-embedding-3-small", "dim": 1536},
}


class Settings(BaseSettings):
    """Runtime configuration.

    Secrets have no defaults. A missing secret puts the service in a clearly reported degraded mode
    (internal routes answer 503, /health names what is missing); a weak or placeholder secret is
    refused by the validator and treated the same way by `get_settings()`.
    """

    model_config = SettingsConfigDict(env_file=".env", env_file_encoding="utf-8", extra="ignore")

    # Auth between Laravel and this service
    INTERNAL_API_SECRET: str | None = Field(default=None, min_length=24)

    # LLM / embeddings. Only the key of the chosen provider is needed.
    LLM_PROVIDER: Literal["gemini", "openai"] = "gemini"
    GEMINI_API_KEY: str | None = Field(default=None, min_length=20)
    # Gemini's OpenAI-compatible endpoint: chat + embeddings with the openai SDK, no extra heavy deps.
    GEMINI_BASE_URL: str = "https://generativelanguage.googleapis.com/v1beta/openai/"
    OPENAI_API_KEY: str | None = Field(default=None, min_length=20)
    LLM_MODEL: str | None = None  # default per provider (see llm_model)
    LLM_TIMEOUT_SECONDS: float = 60.0
    LLM_MAX_RETRIES: int = 2
    LLM_TEMPERATURE: float = 0.1
    # Free-tier protection: at most this many model calls at once, and 429s are retried with backoff.
    LLM_MAX_CONCURRENCY: int = Field(default=2, ge=1, le=16)
    LLM_RATE_LIMIT_RETRIES: int = Field(default=3, ge=0, le=6)
    LLM_RATE_LIMIT_BACKOFF_SECONDS: float = 2.0
    EMBEDDING_MODEL: str | None = None
    EMBEDDING_DIM: int | None = Field(default=None, ge=8, le=4096)

    # Vector store (Qdrant Cloud in production). ":memory:" only in tests. Unset = not configured.
    QDRANT_URL: str | None = None
    QDRANT_API_KEY: str | None = None
    QDRANT_COLLECTION: str = "medimind_report_chunks"

    # Document processing
    OCR_LANGS: str = "eng+hin"
    OCR_DPI: int = Field(default=300, ge=72, le=600)
    OCR_LOW_CONFIDENCE: float = 60.0
    MAX_RENDER_PIXELS: int = 25_000_000  # a page rendered for OCR is scaled down beyond this
    MAX_UPLOAD_BYTES: int = 10 * 1024 * 1024
    MAX_JSON_BODY_BYTES: int = 512 * 1024
    MAX_PDF_PAGES: int = 30
    MIN_TEXT_CHARS_PER_PAGE: int = 30
    MAX_IMAGE_PIXELS: int = 60_000_000
    EXTRACT_TIMEOUT_SECONDS: float = 180.0

    # Chunking / retrieval
    CHUNK_CHARS: int = 1500
    CHUNK_OVERLAP_CHARS: int = 150
    RETRIEVAL_TOP_K: int = 6
    MAX_CHAT_HISTORY_TURNS: int = 10

    # /docs and /openapi.json are off unless explicitly enabled (the engine sits on a public URL).
    ENGINE_DOCS: bool = False
    LOG_LEVEL: str = "INFO"

    _config_errors: list[str] = PrivateAttr(default_factory=list)

    @field_validator("QDRANT_URL", "QDRANT_API_KEY", "GEMINI_API_KEY", "OPENAI_API_KEY", "INTERNAL_API_SECRET",
                     "LLM_MODEL", "EMBEDDING_MODEL", "EMBEDDING_DIM", mode="before")
    @classmethod
    def _blank_is_unset(cls, v):
        return None if isinstance(v, str) and v.strip() == "" else v

    @field_validator("INTERNAL_API_SECRET", "GEMINI_API_KEY", "OPENAI_API_KEY")
    @classmethod
    def _reject_placeholders(cls, v: str | None) -> str | None:
        if v is None:
            return None
        if v.strip().lower() in _WEAK_SECRETS or v.lower().startswith("mock"):
            raise ValueError("placeholder/weak secret is not allowed")
        return v

    # ------------------------------------------------------------ derived values

    @property
    def llm_model(self) -> str:
        return self.LLM_MODEL or _PROVIDER_DEFAULTS[self.LLM_PROVIDER]["llm"]

    @property
    def embedding_model(self) -> str:
        return self.EMBEDDING_MODEL or _PROVIDER_DEFAULTS[self.LLM_PROVIDER]["embedding"]

    @property
    def embedding_dim(self) -> int:
        return self.EMBEDDING_DIM or _PROVIDER_DEFAULTS[self.LLM_PROVIDER]["dim"]

    @property
    def provider_key(self) -> str | None:
        return self.GEMINI_API_KEY if self.LLM_PROVIDER == "gemini" else self.OPENAI_API_KEY

    @property
    def provider_key_name(self) -> str:
        return "GEMINI_API_KEY" if self.LLM_PROVIDER == "gemini" else "OPENAI_API_KEY"

    @property
    def vector_store_configured(self) -> bool:
        return bool(self.QDRANT_URL)

    def problems(self) -> list[str]:
        """Configuration problems, safe to show on /health (names only, never values)."""
        out = list(self._config_errors)
        if not self.INTERNAL_API_SECRET:
            out.append("INTERNAL_API_SECRET not configured: internal routes are disabled")
        if not self.provider_key:
            out.append(f"{self.provider_key_name} not configured: AI features are disabled")
        if not self.vector_store_configured:
            out.append("vector store not configured (QDRANT_URL): reports are analysed but not searchable")
        return out


def load_settings(**overrides) -> Settings:
    """Load settings. A weak/placeholder secret is dropped (treated as missing) and reported, so a
    misconfigured deploy starts and explains itself on /health instead of crash-looping."""
    try:
        return Settings(**overrides)
    except ValidationError as exc:
        bad = {str(e["loc"][0]) for e in exc.errors() if e.get("loc")}
        if not bad or not bad.issubset(SECRET_FIELDS):
            raise
        settings = Settings(**{**overrides, **{name: None for name in bad}})
        settings._config_errors = [f"{name} is a placeholder, weak or too short and was ignored" for name in sorted(bad)]
        return settings


@lru_cache
def get_settings() -> Settings:
    return load_settings()
