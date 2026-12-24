"""Provider selection, the Gemini gateway (with a fake client), free-tier limits, lockdown toggles."""

import asyncio
import json
import math
from types import SimpleNamespace

import pytest
import qdrant_client
from fastapi.testclient import TestClient

from app.api.container import build_services
from app.core.config import Settings, load_settings
from app.core.errors import LLMOutputInvalid, LLMRateLimited
from app.llm.embeddings import GeminiEmbedder, OpenAIEmbedder, UnconfiguredEmbedder
from app.llm.gateway import GeminiGateway, OpenAIGateway, UnconfiguredLLM, check_model_available
from app.llm.limits import CallLimiter, is_rate_limit
from app.llm.schema import GEMINI_ALLOWED_KEYWORDS, GEMINI_TYPES, gemini_schema
from app.main import create_app
from app.retrieval.store import VectorStore
from app.schemas.clinical import (
    BriefLLMOutput,
    IntakeQuestionsLLMOutput,
    IntakeSummaryLLMOutput,
    PrescriptionCheckLLMOutput,
    SoapLLMOutput,
    SuggestionsLLMOutput,
)
from app.schemas.documents import ChatLLMOutput, ReportFindingsLLMOutput
from tests.conftest import HEADERS, SECRET, HashEmbedder

OUTPUT_SCHEMAS = [
    BriefLLMOutput, SoapLLMOutput, IntakeQuestionsLLMOutput, IntakeSummaryLLMOutput,
    SuggestionsLLMOutput, PrescriptionCheckLLMOutput, ReportFindingsLLMOutput, ChatLLMOutput,
]


def make_settings(**over) -> Settings:
    base = {"INTERNAL_API_SECRET": SECRET, "QDRANT_URL": ":memory:", "EMBEDDING_DIM": 64}
    return Settings(_env_file=None, **{**base, **over})


# ------------------------------------------------------------ schema subset


def _walk(node, path="$"):
    assert isinstance(node, dict), path
    for key in node:
        assert key in GEMINI_ALLOWED_KEYWORDS, f"{path}: '{key}' is not accepted by Gemini"
    assert "$ref" not in node and "$defs" not in node
    assert isinstance(node.get("type"), str) and node["type"] in GEMINI_TYPES, f"{path}: bad type {node.get('type')!r}"
    if "enum" in node:
        assert node["type"] == "string" and all(isinstance(v, str) for v in node["enum"]), path
    if node["type"] == "object":
        assert node["properties"], f"{path}: open objects are not allowed"
        assert node["required"] == list(node["properties"]), f"{path}: every field must be required"
        for name, child in node["properties"].items():
            _walk(child, f"{path}.{name}")
    if node["type"] == "array":
        _walk(node["items"], f"{path}[]")


@pytest.mark.parametrize("schema", OUTPUT_SCHEMAS, ids=lambda s: s.__name__)
def test_every_output_schema_is_in_the_subset_gemini_accepts(schema):
    built = gemini_schema(schema)
    _walk(built)
    json.dumps(built)  # serialisable as sent


def test_optional_fields_become_nullable_not_unions():
    lab = gemini_schema(ReportFindingsLLMOutput)["properties"]["values"]["items"]["properties"]
    assert lab["unit"] == {"type": "string", "nullable": True}
    assert lab["flag"]["enum"] == ["normal", "low", "high", "critical", "unknown"]


# ----------------------------------------------------------- provider choice


def test_provider_selection_from_env():
    gem = build_services(make_settings(LLM_PROVIDER="gemini", GEMINI_API_KEY="g" * 30))
    assert isinstance(gem.llm, GeminiGateway) and isinstance(gem.store._embedder, GeminiEmbedder)

    oai = build_services(make_settings(LLM_PROVIDER="openai", OPENAI_API_KEY="sk-" + "a" * 30))
    assert isinstance(oai.llm, OpenAIGateway) and isinstance(oai.store._embedder, OpenAIEmbedder)


def test_only_the_chosen_providers_key_is_needed():
    s = make_settings(LLM_PROVIDER="gemini", GEMINI_API_KEY="g" * 30, OPENAI_API_KEY=None)
    assert s.problems() == []
    s = make_settings(LLM_PROVIDER="openai", GEMINI_API_KEY="g" * 30, OPENAI_API_KEY=None)
    assert any("OPENAI_API_KEY" in p for p in s.problems())


def test_provider_defaults():
    g = make_settings(EMBEDDING_DIM=None, LLM_PROVIDER="gemini")
    assert (g.llm_model, g.embedding_model, g.embedding_dim) == ("gemini-3.5-flash-lite", "gemini-embedding-001", 768)
    o = make_settings(EMBEDDING_DIM=None, LLM_PROVIDER="openai")
    assert (o.llm_model, o.embedding_dim) == ("gpt-4o-mini", 1536)


def test_missing_key_starts_degraded_and_says_why():
    svc = build_services(make_settings(GEMINI_API_KEY=None))
    assert isinstance(svc.llm, UnconfiguredLLM) and isinstance(svc.store._embedder, UnconfiguredEmbedder)
    with TestClient(create_app(svc)) as c:
        health = c.get("/health").json()
        assert health["status"] == "degraded" and health["llm"] == "not configured"
        assert any("GEMINI_API_KEY" in p for p in health["problems"])
        r = c.post("/internal/v1/briefs", headers=HEADERS, json={"encounter_id": 1, "chief_complaint": "Ear pain"})
        assert r.status_code == 503 and r.json()["error"]["code"] == "llm_not_configured"


def test_weak_secret_is_dropped_and_reported_instead_of_crashing(monkeypatch):
    monkeypatch.setenv("INTERNAL_API_SECRET", "super-secret-token")
    s = load_settings(_env_file=None)
    assert s.INTERNAL_API_SECRET is None
    assert any("INTERNAL_API_SECRET is a placeholder" in p for p in s.problems())


def test_missing_internal_secret_closes_every_internal_route(monkeypatch, services):
    from app.core.config import get_settings

    monkeypatch.delenv("INTERNAL_API_SECRET")
    get_settings.cache_clear()
    try:
        with TestClient(create_app(services)) as c:
            r = c.post("/internal/v1/briefs", headers=HEADERS, json={})
            assert r.status_code == 503 and r.json()["error"]["code"] == "engine_not_configured"
    finally:
        get_settings.cache_clear()


# --------------------------------------------------------------- Gemini gateway


class FakeCompletions:
    def __init__(self, outcomes):
        self.outcomes = list(outcomes)
        self.requests = []

    async def create(self, **kwargs):
        self.requests.append(kwargs)
        outcome = self.outcomes.pop(0)
        if isinstance(outcome, Exception):
            raise outcome
        return SimpleNamespace(
            choices=[SimpleNamespace(message=SimpleNamespace(content=outcome))],
            usage=SimpleNamespace(prompt_tokens=12, completion_tokens=7),
        )


class FakeGeminiClient:
    def __init__(self, outcomes=(), models=("gemini-3.5-flash-lite",)):
        self.chat = SimpleNamespace(completions=FakeCompletions(outcomes))
        self._models = models

        async def _list():
            return SimpleNamespace(data=[SimpleNamespace(id=f"models/{m}") for m in self._models])

        self.models = SimpleNamespace(list=_list)


class RateLimitError(Exception):
    """Shaped like openai.RateLimitError."""

    status_code = 429


async def no_sleep(_):
    return None


def gateway(outcomes, **over):
    s = make_settings(GEMINI_API_KEY="g" * 30, **over)
    limiter = CallLimiter(s, sleep=no_sleep)
    return GeminiGateway(s, limiter, client=FakeGeminiClient(outcomes))


SOAP_JSON = json.dumps({"subjective": "s", "objective": "o", "assessment": "a", "plan": "p"})


async def test_gemini_gateway_sends_the_gemini_schema_and_parses_the_answer():
    gw = gateway([SOAP_JSON])
    out, meta = await gw.structured(SoapLLMOutput, task="soap", prompt_version="v", system="sys", user="<case>x</case>")
    assert out == SoapLLMOutput(subjective="s", objective="o", assessment="a", plan="p")
    assert (meta.model, meta.input_tokens, meta.output_tokens) == ("gemini-3.5-flash-lite", 12, 7)
    sent = gw._client.chat.completions.requests[0]
    assert sent["response_format"]["json_schema"]["schema"] == gemini_schema(SoapLLMOutput)
    assert sent["messages"][0] == {"role": "system", "content": "sys"}


async def test_gemini_gateway_accepts_fenced_json():
    out, _ = await gateway(["```json\n" + SOAP_JSON + "\n```"]).structured(
        SoapLLMOutput, task="soap", prompt_version="v", system="s", user="u")
    assert out.plan == "p"


@pytest.mark.parametrize("bad", ["not json", json.dumps({"subjective": "only one field"}), ""])
async def test_malformed_model_output_is_a_typed_error(bad):
    with pytest.raises(LLMOutputInvalid):
        await gateway([bad]).structured(SoapLLMOutput, task="soap", prompt_version="v", system="s", user="u")


async def test_429_is_retried_with_backoff_then_succeeds():
    sleeps = []

    async def record(delay):
        sleeps.append(delay)

    s = make_settings(GEMINI_API_KEY="g" * 30, LLM_RATE_LIMIT_BACKOFF_SECONDS=1.0)
    gw = GeminiGateway(s, CallLimiter(s, sleep=record), client=FakeGeminiClient([RateLimitError(), RateLimitError(), SOAP_JSON]))
    out, _ = await gw.structured(SoapLLMOutput, task="soap", prompt_version="v", system="s", user="u")
    assert out.plan == "p" and sleeps == [1.0, 2.0]


async def test_persistent_429_becomes_llm_rate_limited_after_three_retries():
    gw = gateway([RateLimitError()] * 4)
    with pytest.raises(LLMRateLimited):
        await gw.structured(SoapLLMOutput, task="soap", prompt_version="v", system="s", user="u")
    assert len(gw._client.chat.completions.requests) == 4  # first try + 3 retries


def test_rate_limited_maps_to_http_503_with_a_stable_code(client, llm):
    llm.error = LLMRateLimited()
    r = client.post("/internal/v1/briefs", headers=HEADERS, json={"encounter_id": 1, "chief_complaint": "Ear pain"})
    assert r.status_code == 503
    assert r.json()["error"]["code"] == "llm_rate_limited"
    assert "free tier" in r.json()["error"]["message"]


def test_is_rate_limit_recognises_wrapped_errors():
    wrapped = RuntimeError("x")
    wrapped.__cause__ = RateLimitError()
    assert is_rate_limit(wrapped) and not is_rate_limit(ValueError("nope"))


async def test_semaphore_bounds_concurrent_model_calls():
    limiter = CallLimiter(make_settings(LLM_MAX_CONCURRENCY=2), sleep=no_sleep)
    active = peak = 0

    async def call():
        nonlocal active, peak
        active += 1
        peak = max(peak, active)
        await asyncio.sleep(0.01)
        active -= 1
        return "ok"

    results = await asyncio.gather(*(limiter.run("t", call) for _ in range(6)))
    assert results == ["ok"] * 6 and peak == 2


async def test_model_check_warns_with_the_available_models(caplog):
    gw = gateway([])
    assert await check_model_available(gw, "gemini-3.5-flash-lite") is True
    assert await check_model_available(gw, "gemini-9-ultra") is False
    warning = next(r for r in caplog.records if r.getMessage() == "llm_model_not_found")
    assert warning.available_models == ["gemini-3.5-flash-lite"]


async def test_gemini_embedder_truncates_and_normalises():
    class Emb:
        async def create(self, model, input):
            return SimpleNamespace(data=[SimpleNamespace(index=i, embedding=[3.0, 4.0] + [0.0] * 6 + [1.0] * 100) for i, _ in enumerate(input)])

    s = make_settings(GEMINI_API_KEY="g" * 30, EMBEDDING_DIM=8)
    emb = GeminiEmbedder(s, CallLimiter(s), client=SimpleNamespace(embeddings=Emb()))
    vec = await emb.embed_query("x")
    assert vec == [0.6, 0.8] + [0.0] * 6 and math.isclose(sum(v * v for v in vec), 1.0)


# ------------------------------------------------------------------ lockdown


def test_docs_are_off_by_default_and_switchable(services):
    with TestClient(create_app(services, make_settings())) as c:
        assert c.get("/docs").status_code == 404 and c.get("/openapi.json").status_code == 404
    with TestClient(create_app(services, make_settings(ENGINE_DOCS=True))) as c:
        assert c.get("/docs").status_code == 200 and c.get("/openapi.json").status_code == 200


def test_oversized_json_body_is_rejected_before_parsing(client, llm):
    big = {"encounter_id": 1, "chief_complaint": "x" * (600 * 1024)}
    r = client.post("/internal/v1/briefs", headers=HEADERS, json=big)
    assert r.status_code == 413 and r.json()["error"]["code"] == "request_too_large"
    assert llm.calls == []


def test_oversized_upload_is_rejected(client, settings, llm):
    data = b"%PDF-" + b"0" * (settings.MAX_UPLOAD_BYTES + 300 * 1024)
    r = client.post("/internal/v1/reports/ingest", headers=HEADERS, data={"report_id": 1, "patient_id": 1},
                    files={"file": ("big.pdf", data, "application/pdf")})
    assert r.status_code == 413 and llm.calls == []


def test_secret_check_happens_before_any_body_is_processed(client, llm):
    r = client.post("/internal/v1/briefs", headers={"X-Internal-Secret": SECRET[:-1] + "x"}, json={"encounter_id": 1, "chief_complaint": "a"})
    assert r.status_code == 401 and llm.calls == []


# -------------------------------------------------------------------- Qdrant


def test_vector_store_not_configured_is_reported_and_ingest_still_works(llm, ocr):
    from tests.test_api import findings
    from tests.conftest import make_text_pdf
    from app.schemas.documents import ReportFindingsLLMOutput

    s = make_settings(QDRANT_URL=None, GEMINI_API_KEY="g" * 30)
    svc = build_services(s, llm=llm, embedder=HashEmbedder(64), ocr=ocr)
    llm.will_return(ReportFindingsLLMOutput, findings())
    with TestClient(create_app(svc)) as c:
        assert c.get("/health").json()["vector_store"] == "vector store not configured"
        assert c.get("/ready").json()["index"] is False
        r = c.post("/internal/v1/reports/ingest", headers=HEADERS, data={"report_id": 1, "patient_id": 2},
                   files={"file": ("r.pdf", make_text_pdf("Hemoglobin 9.1 g/dL reference 12.0-16.0 " * 3), "application/pdf")})
        assert r.status_code == 200 and r.json()["chunks_indexed"] == 0


async def test_collection_is_created_with_patient_index_and_recreated_on_dimension_change():
    from qdrant_client.http import models as qm

    client = qdrant_client.QdrantClient(location=":memory:")
    client.create_collection("medimind_report_chunks", vectors_config=qm.VectorParams(size=32, distance=qm.Distance.COSINE))
    store = VectorStore(client, HashEmbedder(64), make_settings(EMBEDDING_DIM=64))
    await store.startup()
    assert client.get_collection("medimind_report_chunks").config.params.vectors.size == 64


async def test_delete_patient_vectors_route(client, llm):
    from tests.test_api import findings, ingest
    from app.schemas.documents import ReportFindingsLLMOutput

    llm.will_return(ReportFindingsLLMOutput, findings())
    ingest(client, report_id=21, patient_id=8)
    r = client.delete("/internal/v1/patients/8/vectors", headers=HEADERS)
    assert r.json() == {"patient_id": 8, "deleted": True}
    assert client.delete("/internal/v1/patients/8/vectors").status_code == 401
