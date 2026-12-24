from dataclasses import dataclass, field
from typing import Any

from app.core.config import Settings
from app.documents.extract import DocumentExtractor
from app.documents.ocr import OcrEngine, TesseractOcr
from app.llm.embeddings import Embedder, GeminiEmbedder, OpenAIEmbedder, UnconfiguredEmbedder
from app.llm.gateway import GeminiGateway, OpenAIGateway, StructuredLLM, UnconfiguredLLM
from app.llm.limits import CallLimiter
from app.pipelines.chat import ChatPipeline
from app.pipelines.clinical import ClinicalPipelines
from app.pipelines.report_ingest import ReportIngestPipeline
from app.retrieval.store import VectorStore, make_client

_UNSET = object()


@dataclass
class Services:
    settings: Settings
    ocr: OcrEngine
    store: VectorStore
    clinical: ClinicalPipelines
    reports: ReportIngestPipeline
    chat: ChatPipeline
    llm: Any = None
    status: dict = field(default_factory=dict)  # startup checks, e.g. {"model_available": True}


def make_llm(settings: Settings, limiter: CallLimiter) -> StructuredLLM:
    """Pick the chat gateway from LLM_PROVIDER. Only the chosen provider's key is needed."""
    if not settings.provider_key:
        return UnconfiguredLLM(settings.provider_key_name)
    if settings.LLM_PROVIDER == "gemini":
        return GeminiGateway(settings, limiter)
    return OpenAIGateway(settings, limiter)


def make_embedder(settings: Settings, limiter: CallLimiter) -> Embedder:
    if not settings.provider_key:
        return UnconfiguredEmbedder(settings.provider_key_name)
    if settings.LLM_PROVIDER == "gemini":
        return GeminiEmbedder(settings, limiter)
    return OpenAIEmbedder(settings, limiter)


def build_services(
    settings: Settings,
    *,
    llm: StructuredLLM | None = None,
    embedder: Embedder | None = None,
    ocr: OcrEngine | None = None,
    qdrant_client: Any = _UNSET,
) -> Services:
    """Wire the object graph. Production passes nothing and gets the real providers;
    tests pass their own doubles for the provider boundaries only."""
    limiter = CallLimiter(settings)  # one limiter for chat and embeddings: they share the provider quota
    llm = llm or make_llm(settings, limiter)
    embedder = embedder or make_embedder(settings, limiter)
    ocr = ocr or TesseractOcr(settings.OCR_LANGS)
    client = make_client(settings) if qdrant_client is _UNSET else qdrant_client
    store = VectorStore(client, embedder, settings)
    extractor = DocumentExtractor(settings, ocr)
    return Services(
        settings=settings,
        ocr=ocr,
        store=store,
        clinical=ClinicalPipelines(llm),
        reports=ReportIngestPipeline(settings, extractor, llm, store),
        chat=ChatPipeline(settings, llm, store),
        llm=llm,
    )
