# MediMind AI

**Live demo:** LIVE_URL (fictional patients only; the first click after a quiet spell can take up to a minute while the free servers wake up)

Clinic workflow platform for an ENT practice. It moves a patient through **reception → junior doctor intake → senior doctor review → SOAP note → prescription → follow-up**, with AI assistance at each clinical step.

The AI assists; it never decides. Every AI output is a labelled draft for a licensed doctor to review, and AI only runs for patients who consented.

Deploying it yourself (free tiers: Vercel, Render, Neon, Qdrant Cloud, Gemini): see **[DEPLOY.md](DEPLOY.md)**.

## What it really does

- **Four role portals** with server-side role checks: reception, junior doctor, senior doctor, admin.
- **Reception**: registers patients with allergies and separate data/AI consents, books appointments, checks patients in for the junior doctor, uploads reports (PDF, JPG, PNG, WEBP; checked by their bytes).
- **Junior doctor**: AI-suggested intake questions, a structured case summary, and a hand-off to a chosen senior doctor. Red flags (airway, neck swelling, mastoid signs, sudden hearing loss, …) raise the risk **in code**; the model can raise it further but never lower it.
- **Senior doctor**: an AI pre-consultation brief, report findings with the page each value came from, a grounded chat that must cite the chart or a report excerpt (uncited answers become "not found in the record"), a SOAP draft to edit and sign, and prescriptions.
- **Prescription safety**: every medicine, catalogue or free text, is checked against recorded allergies by deterministic rules. A critical conflict (e.g. amoxicillin with a penicillin allergy) blocks approval unless the prescribing doctor explicitly overrides it. This works without the AI and without consent.
- **Reports and OCR**: PDF text layers are used when present. Scanned pages and photos are OCR'd locally (Tesseract eng+hin at 300 dpi, EXIF and orientation fixed), with per-page confidence. Hard-to-read scans are flagged. Lab values are flagged only against the reference range printed on the report. The doctor can open the extracted text next to the original.
- **Admin**: staff management, analytics, and an audit trail of who viewed or changed each patient record, report and prescription. The trail stores field names, never values.
- **Demo mode**: one-click "Try as …" sign-in per role, 8 fictional patients at every workflow stage, three sample reports (a text PDF, a scanned image, a phone photo), and a reset every day.

Similar past cases are a plain keyword match on diagnosis (or complaint) over completed visits of patients who consented to data use, shown de-identified; no AI is involved.

Not implemented: voice dictation, outcome projections, SMS delivery (OTP sign-in is hidden without an SMS provider).

## Try the demo (one role at a time)

1. **Reception** (Asha Menon): press *Send to doctor* on a waiting patient, or register a new one.
2. **Junior doctor** (Dr. Kabir Rao): open Imran Sheikh, generate the AI intake questions, answer them, create the summary and hand the case to Dr. Meera Iyer. Meenakshi Rao has no AI consent, so her AI features stay locked.
3. **Senior doctor** (Dr. Meera Iyer): open Rohan Kulkarni. Generate the brief, ask the chat about the CBC report (check the citations), open the photographed lab report (extracted text, OCR confidence, flagged value), draft and sign the SOAP note, and try to prescribe Amoxicillin (penicillin allergy).
4. **Admin**: open the audit trail.

## Architecture (as deployed)

```
            Browser
               │ HTTPS (only ever the Vercel origin; httpOnly session cookie + CSRF)
               ▼
  Vercel ── Next.js 15 web app ── /api proxy (server-side)
               │
               ▼
  Render ── Laravel 13 API  (nginx + php-fpm + queue worker + scheduler)  ──── Neon Postgres
               │ X-Internal-Secret                                            (all data, report files)
               ▼
  Render ── AI engine (FastAPI + LangGraph, Tesseract OCR)  ──── Gemini API (chat + embeddings)
                                                            └─── Qdrant Cloud (report chunks, per patient)
```

Key rules:
- **Laravel is the only public API.** The browser never talks to the AI engine. The engine refuses every internal call without the shared secret, and its docs are off.
- **Laravel owns all data.** It sends the engine only the context each call needs, never the patient's name, phone or address. The engine keeps nothing except the vector index.
- **AI needs patient consent** (`ai_assistance`, recorded at registration). Without it, no patient data leaves Laravel.
- **No invented clinical data.** If the AI is unavailable, the UI says why ("waking up", "busy on the free tier", …) and offers a retry; nothing is made up and nothing is saved.

Locally, `docker compose` runs the same pieces with Postgres and Qdrant containers. See [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) for the pipelines and data flows, and [docs/SECURITY.md](docs/SECURITY.md) and the Security section of [DEPLOY.md](DEPLOY.md) for the security model.

## Repository layout

```
backend/              Laravel 13 API (PHP 8.3): controllers → services → repositories
  app/Services/Ai/    context builder, consent, assistant (chat/intake/suggestions), report analysis
  app/Services/Clinical/DrugAllergyChecker.php   deterministic allergy rules
  app/Services/Reports/                          report file store (disk or database) and byte checks
  database/seeders/DemoSeeder.php + files/       fictional demo data and sample reports
  docker/                                        nginx, php-fpm, supervisord, entrypoint
medimind-ai-engine/   FastAPI engine: pipelines, prompts, OCR, retrieval, safety rules (see its README)
frontend/             Next.js 15 (App Router, Zustand, Tailwind)
scripts/              smoke-live.sh (post-deploy check), generate_demo_reports.py
docs/                 architecture and security documentation
render.yaml           the two Render services
docker-compose.yml    full local stack
```

## Run with Docker (local)

```bash
cp .env.example .env      # fill APP_KEY, POSTGRES_PASSWORD, INTERNAL_API_SECRET, GEMINI_API_KEY
docker compose up -d --build
```

Open http://localhost:3000. The backend container runs the migrations on start. With `DEMO_MODE=true` it also
seeds the demo. Otherwise, create the first admin with `docker compose exec backend php artisan db:seed --force`
(set `SEED_ADMIN_PASSWORD` first). Compose refuses to start if a required secret is missing.

## Run locally without Docker

```bash
# AI engine (Qdrant on :6333 for retrieval; Tesseract with eng+hin for OCR)
cd medimind-ai-engine && python -m venv venv && source venv/bin/activate   # Windows: venv\Scripts\activate
pip install -r requirements-dev.txt
cp .env.example .env            # INTERNAL_API_SECRET (24+ chars), GEMINI_API_KEY, QDRANT_URL
uvicorn app.main:app --port 8080

# Backend (PHP 8.3+)
cd backend && composer install && cp .env.example .env && php artisan key:generate
# set FASTAPI_URL=http://localhost:8080 and FASTAPI_INTERNAL_SECRET=<same secret as the engine>
php artisan migrate --seed && php artisan serve --port 8000
php artisan queue:work          # report analysis runs here

# Frontend
cd frontend && npm install && npm run dev
```

## Tests

| Suite | Command | Needs |
|---|---|---|
| Backend (PHPUnit, incl. `FullClinicWorkflowTest`) | `cd backend && php artisan test` | PHP 8.3 (SQLite in memory) |
| AI engine (pytest) | `cd medimind-ai-engine && pytest` | nothing: no network, no API key |
| Frontend (Vitest) | `cd frontend && npm test` | nothing |
| Frontend static | `cd frontend && npx tsc --noEmit && npm run lint && npm run build` | |
| Deployed app | `scripts/smoke-live.sh https://<app>.vercel.app` | bash, curl, python3 |

The engine and backend tests replace only the outside-world boundaries (LLM, embeddings, Tesseract, the
engine's HTTP API). Real OCR needs Tesseract and is exercised in the Docker image. GitHub Actions runs all
three suites and the dependency audits on every push.

## Known limitations

- Any doctor can open any patient in the clinic (no per-doctor assignment checks). There is one clinic per deployment.
- Report files are stored in Postgres without application-level encryption (the database's encryption at rest applies). No antivirus scan of uploads.
- On the free tiers, the first request after 15 idle minutes waits for the servers to wake (up to about a minute), and Gemini's free quota can briefly answer "busy".
- On the free Gemini tier, prompts may be used by Google to improve its products, so the demo uses fictional data only.
- The formulary list in the prescription builder is a static convenience list (`frontend/lib/formulary.ts`).
- OTP sign-in needs an SMS provider (implement `App\Contracts\SmsGateway`); without one it is hidden.

## Further reading

- [DEPLOY.md](DEPLOY.md): free-tier deployment, env vars, decisions, limits, security
- [AI engine README](medimind-ai-engine/README.md)
- [Architecture & data flows](docs/ARCHITECTURE.md)
- [Security model](docs/SECURITY.md)
