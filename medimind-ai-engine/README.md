# MediMind AI Engine

Private FastAPI service. It is called only by the Laravel backend and is **not** exposed to browsers.
Laravel owns all patient data and sends the context needed for each call; this service is stateless
apart from the vector index of report chunks.

## Layout

```
app/
  main.py            app factory, request-id middleware, error envelope
  api/               routes + service container (dependency wiring)
  core/              settings (fail-fast), typed errors, security, structured logging
  llm/               Gemini / OpenAI chat gateways, embeddings, free-tier limiter, Gemini schema rewrite
  prompts/           versioned prompts
  schemas/           request/response contracts and strict LLM output schemas
  documents/         file validation, PDF text layer, OCR (Tesseract: EXIF + OSD rotation, confidence), chunking
  retrieval/         Qdrant store; every query is filtered by patient_id
  pipelines/         clinical.py (brief, SOAP, intake, suggestions, Rx check),
                     report_ingest.py and chat.py (LangGraph graphs)
  validation/        deterministic safety rules (red flags, drug allergies, lab flags)
```

## API (`/internal/v1`, header `X-Internal-Secret`)

| Method | Path | Purpose |
|---|---|---|
| POST | `/briefs` | Pre-consultation doctor brief + risk level |
| POST | `/soap` | Draft SOAP note |
| POST | `/intake/questions` | Next intake questions for the junior doctor |
| POST | `/intake/summary` | Structured case summary |
| POST | `/suggestions` | Differentials, investigations, draft medications |
| POST | `/prescriptions/check` | Allergy (rule) + interaction (model) alerts |
| POST | `/reports/ingest` | multipart file -> extract/OCR -> findings -> index |
| DELETE | `/reports/{id}` | Remove a report from the index |
| DELETE | `/patients/{id}/vectors` | Remove all of a patient's chunks (daily demo reset) |
| POST | `/chat` | Grounded, cited answer for one patient |

`GET /health` (liveness + which settings are missing, by name) and `GET /ready` (index + OCR) are
unauthenticated and return no data. `/docs` and `/openapi.json` exist only with `ENGINE_DOCS=true`.

Errors are always `{"error": {"code", "message", "request_id"}}` with a real HTTP status
(422 validation, 400/413/415 file, 422 `ocr_failed`, 502 LLM, 503 `llm_rate_limited`, retrieval/OCR
unavailable, `llm_not_configured`, `engine_not_configured`).
The service never returns 200 with error text in the payload.

## Safety design

- Red-flag risk floors are computed in code; the model can raise risk but never lower it below the floor.
- Drug-allergy contraindications are rule-based; model alerts are labelled `source: "model"`.
- Lab flags are re-derived from the printed reference range; a range that is not printed on the report is
  dropped (never invented), and values are also parsed from the text and cited by page.
- OCR'd pages carry a mean word confidence; below 60 the report is marked "hard to read".
- Chat answers must cite a provided source; uncited answers are replaced by "not found in record".
- Logs carry ids, timings and token counts only, never clinical text.

## Configuration

See `.env.example`. `LLM_PROVIDER=gemini` (default) needs `GEMINI_API_KEY`; `openai` needs `OPENAI_API_KEY`.
`INTERNAL_API_SECRET` must be 24+ chars; placeholder values are ignored and reported on `/health`.
Missing values never crash the service: it starts degraded and says what is missing.

Free-tier limits: at most `LLM_MAX_CONCURRENCY` (2) model calls at once; a 429 is retried 3 times with
backoff, then answered as `503 llm_rate_limited`.

Deployment: a Render free web service built from this folder's Dockerfile (see `/DEPLOY.md`).

## Develop and test

```bash
python -m venv venv && venv\Scripts\activate          # Windows
pip install -r requirements-dev.txt
pytest                                                 # no network, no API key needed
```

Tests replace only the LLM, embedding and OCR providers (pytesseract's calls are faked); PDF parsing, chunking, Qdrant (in memory),
LangGraph and FastAPI run for real. Real OCR requires Tesseract with `eng` and `hin` language data
(installed in the Docker image).
