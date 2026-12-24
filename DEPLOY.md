# Deploying MediMind on free hosting

Five free services, no card needed: **Vercel** (web app), **Render** (Laravel API and AI engine, two free web
services), **Neon** (Postgres), **Qdrant Cloud** (vector store) and a **Gemini** API key (LLM and embeddings).

The Docker images in this repo were **not built** while preparing this guide (no Docker daemon was available).
Their commands were run directly instead: the API's entrypoint steps against Postgres 16, the engine with
uvicorn, and the web app with `next start`. The smoke test (`scripts/smoke-live.sh`) passed against that
local stack. Render builds the images on the first deploy. If a build fails, its log names the step.

---

## 1. Architecture of the deployed app

```
Browser ──HTTPS──► Vercel: Next.js web app + /api proxy (session cookie on the Vercel domain)
                      │ server-side fetch
                      ▼
                   Render: Laravel API (nginx + php-fpm + queue worker + scheduler) ──► Neon Postgres
                      │ X-Internal-Secret
                      ▼
                   Render: AI engine (FastAPI, Tesseract OCR) ──► Gemini API (chat + embeddings)
                                                              └─► Qdrant Cloud (report chunks)
```

1. The browser only talks to the Vercel origin. Next.js forwards `/api/*` and `/sanctum/*` to Laravel on the server side.
2. Laravel is the only public API and owns all the data in Neon. It has the users, patients, notes and report files (stored as `bytea`).
3. Laravel calls the AI engine on Render with a shared secret. The engine never gets a patient's name, phone or address.
4. The engine runs OCR locally and sends only the extracted text to Gemini. It keeps nothing except the vector index in Qdrant.
5. AI output is always a labelled draft that a doctor reviews. It only runs for patients who consented.

---

## 2. Accounts to create (all free, no card)

| Service | What for | Sign up |
|---|---|---|
| GitHub | the repo (you have it) | |
| Neon | Postgres database | https://neon.tech |
| Qdrant Cloud | vector store (free 1 GB cluster) | https://cloud.qdrant.io |
| Google AI Studio | Gemini API key | https://aistudio.google.com/apikey |
| Render | API + AI engine (two free web services) | https://render.com |
| Vercel | web app (Hobby) | https://vercel.com (the web app may already be there) |

---

## 3. Environment variables, per service

Generate the two secrets on your laptop:

```bash
cd backend && php artisan key:generate --show                    # APP_KEY   (or: docker run --rm php:8.3-cli php -r 'echo "base64:".base64_encode(random_bytes(32)), PHP_EOL;')
python -c "import secrets; print(secrets.token_urlsafe(32))"     # INTERNAL_API_SECRET / FASTAPI_INTERNAL_SECRET
```

### Render: `medimind-ai-engine` (Docker, root directory `medimind-ai-engine`)

| Variable | Value / where it comes from |
|---|---|
| `INTERNAL_API_SECRET` | the generated shared secret (24+ chars) |
| `LLM_PROVIDER` | `gemini` |
| `GEMINI_API_KEY` | Google AI Studio → *Get API key* |
| `QDRANT_URL` | Qdrant Cloud → cluster → *Cluster URL* (`https://….cloud.qdrant.io:6333`) |
| `QDRANT_API_KEY` | Qdrant Cloud → cluster → *API Keys* → create |
| `LLM_MAX_CONCURRENCY` | `2` (optional) |
| `ENGINE_DOCS` | `false` (optional; `true` exposes `/docs`) |

Optional: `OPENAI_API_KEY` with `LLM_PROVIDER=openai`, plus `LLM_MODEL`, `EMBEDDING_MODEL` and `EMBEDDING_DIM`. Each is explained in `medimind-ai-engine/.env.example`.

### Render: `medimind-api` (Docker, root directory `backend`)

| Variable | Value / where it comes from |
|---|---|
| `APP_KEY` | the generated `base64:…` key. **Keep it**: encrypted patient fields can't be read without it |
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` |
| `APP_URL` | this service's URL, e.g. `https://medimind-api.onrender.com` |
| `FRONTEND_URL` | the Vercel URL, e.g. `https://medimind-demo.vercel.app` (CORS) |
| `SANCTUM_STATEFUL_DOMAINS` | the Vercel **host only**, e.g. `medimind-demo.vercel.app` |
| `SESSION_SECURE_COOKIE` | `true` |
| `SESSION_SAME_SITE` | `lax` |
| `SESSION_DRIVER` / `CACHE_STORE` / `QUEUE_CONNECTION` | `database` / `database` / `database` |
| `TRUSTED_PROXIES` | `*` |
| `DB_CONNECTION` | `pgsql` |
| `DB_URL` | Neon → *Connection string*, **Pooled** ON (host contains `-pooler`, ends `?sslmode=require`) |
| `DB_MIGRATE_URL` | optional: the same string with Pooled OFF (direct host), used only for migrations |
| `FASTAPI_URL` | the engine's URL, e.g. `https://medimind-ai-engine.onrender.com` |
| `FASTAPI_INTERNAL_SECRET` | the **same** shared secret as the engine's `INTERNAL_API_SECRET` |
| `REPORT_STORAGE` | `database` (report files survive Render's disk wipes) |
| `DEMO_MODE` | `true` (one-click demo sign-in, fictional data, daily reset, **deletes all patients daily**) |
| `OTP_SMS_DRIVER` | `log` (no SMS provider: OTP sign-in stays hidden) |

Leave `SESSION_DOMAIN` unset.

### Vercel: the web app (root directory `frontend`)

| Variable | Value |
|---|---|
| `BACKEND_INTERNAL_URL` | the API's Render URL, e.g. `https://medimind-api.onrender.com` |
| `FRONTEND_ORIGIN` | the Vercel URL, e.g. `https://medimind-demo.vercel.app` |
| `NEXT_PUBLIC_DEMO_MODE` | `true` (read at **build** time: redeploy after changing it) |

`render.yaml` lists the Render variables. Every secret in it is `sync: false`, so no value lives in git.

---

## 4. Deploy, click by click (in this order)

The API needs the Vercel host, and Vercel needs the API URL. So pick the Vercel project name first: a project
named `medimind-demo` is served at `https://medimind-demo.vercel.app`. If the name is taken, put the real
host into the two Render variables afterwards and redeploy.

### 4.1 Neon (database)
1. Sign in to https://console.neon.tech → **New project**. Name it `medimind`, use Postgres 16, and pick a region close to your Render region (for example AWS Singapore with Render Singapore).
2. On the project dashboard, click **Connect**. With **Connection pooling** ON, copy the string: that is `DB_URL`.
3. Optional: turn pooling OFF and copy again: that is `DB_MIGRATE_URL`.

### 4.2 Qdrant Cloud (vector store)
1. Sign in to https://cloud.qdrant.io → **Clusters** → **Create** → **Free** cluster, in a region near Render.
2. Open the cluster and copy the **Cluster URL**: that is `QDRANT_URL` (keep the `:6333`).
3. Under **API Keys**, create a key and copy it: that is `QDRANT_API_KEY`.
4. You don't need to create a collection: the engine creates `medimind_report_chunks` (768 dims, with a `patient_id` index) on start.

### 4.3 Gemini key
1. https://aistudio.google.com/apikey → **Create API key**, then copy it: that is `GEMINI_API_KEY`.

### 4.4 Render: AI engine
1. https://dashboard.render.com → **New** → **Web Service** → **Public Git Repository**, and enter `https://github.com/vivabaranwal/medimindai`.
2. Name it `medimind-ai-engine`, set **Language** to **Docker**, **Branch** to `main` and **Root Directory** to `medimind-ai-engine`. **Instance type**: **Free**.
3. Under **Environment Variables**, add the engine variables from section 3.
4. Under **Advanced**, set **Health Check Path** to `/health`.
5. Click **Create Web Service** and wait for *Live*. The first build takes a few minutes, because it installs Tesseract.
6. Open `https://medimind-ai-engine.onrender.com/health`. It should say `"llm": "configured"` and `"vector_store": "configured"`. A missing value is named there.

### 4.5 Render: Laravel API
1. **New** → **Web Service** → **Public Git Repository** → the same repo URL.
2. Name it `medimind-api`, set **Language** to **Docker**, **Branch** to `main` and **Root Directory** to `backend`. **Instance type**: **Free**.
3. Add the API variables from section 3. `FASTAPI_URL` is the engine URL from 4.4.
4. Under **Advanced**, set **Health Check Path** to `/up`.
5. Click **Create Web Service**. On start, the container runs the migrations, caches the config and seeds the demo (8 fictional patients, 4 staff and 3 sample reports). The queue worker then analyses the 3 reports.
6. Open `https://medimind-api.onrender.com/up`. It should show `"database": "ok"` and `"engine": "ok"` (or `"waking"` for up to a minute).

(Alternative: **New** → **Blueprint** with this repo uses `render.yaml` to create both services at once. That
needs your GitHub account connected to Render.)

### 4.6 Vercel: web app
1. If the web app is already on Vercel, open that project and go to **Settings**. Otherwise: **Add New** → **Project** → import `vivabaranwal/medimindai`, and use your chosen project name.
2. **Root Directory**: `frontend`. **Framework**: Next.js (auto-detected).
3. Under **Environment Variables**, add the three Vercel variables from section 3, for Production.
4. Click **Deploy**, or **Redeploy** on an existing project so it picks up `NEXT_PUBLIC_DEMO_MODE`.
5. If the final Vercel host differs from what you put in `FRONTEND_URL` / `SANCTUM_STATEFUL_DOMAINS` on Render, fix those two values there and use **Manual Deploy** → **Deploy latest commit**.

### 4.7 Redeploys
Render services created from a **public repository URL do not redeploy on push**: use **Manual Deploy** on
each service after merging. To automate it, either connect GitHub in Render or add each service's
**Deploy Hook** URL as the GitHub secrets `RENDER_API_DEPLOY_HOOK` and `RENDER_ENGINE_DEPLOY_HOOK`. With those
secrets set, `.github/workflows/deploy-render.yml` triggers the hooks on pushes to `main`. Vercel redeploys on
push if the project is connected to the repo.

Finally, put the Vercel URL into the `LIVE_URL` placeholder at the top of `README.md`.

---

## 5. How to check it works

URLs:
- Web app: `https://<app>.vercel.app`
- API health (through the web app): `https://<app>.vercel.app/api/health`
- API health (direct): `https://medimind-api.onrender.com/up`
- Engine health: `https://medimind-ai-engine.onrender.com/health`

Smoke test in 3 steps:
1. Open the web app. If the services were asleep, a **"Waking up the clinic server"** banner shows for up to a minute. Then click **Try as Reception** and press **Send to doctor** on Arjun Mehta.
2. Click **Try as Junior doctor**, open Imran Sheikh and generate the AI intake questions, then the summary. Hand the case to Dr. Meera Iyer.
3. Click **Try as Senior doctor** and open Rohan Kulkarni. Generate the brief, ask the chat about the CBC report and check its citations. Open the photographed lab report and use **View extracted text** to see the text, its OCR confidence and the flagged abnormal value. Prescribing Amoxicillin is blocked by the penicillin allergy. Then **Try as Admin** → audit trail.

Scripted check, from any machine with bash, curl and python3:

```bash
scripts/smoke-live.sh https://<app>.vercel.app
```

It waits for health, signs in as each demo role through the Vercel proxy (CSRF cookie plus session cookie,
no password) and calls one read endpoint per role.

---

## 6. Decisions

1. **The AI engine runs on Render free, not a Hugging Face Space.** Docker Spaces now need a paid plan on this account. So the engine is a second free Render web service (Docker, 512 MB, sleeps after 15 idle minutes), defined in `render.yaml` next to the API. The Hugging Face Space README and push workflow are not added. `deploy-render.yml` (deploy hooks, optional) replaces the push workflow.
2. **Memory stays small: no torch and no local models.** Chat and embeddings go to the Gemini API through its **OpenAI-compatible endpoint** with the `openai` SDK the engine already had, not `langchain-google-genai`. That adds no dependency and keeps one request path. `LLM_PROVIDER=openai` still uses LangChain's `ChatOpenAI`. One uvicorn worker. Tesseract is installed with apt in the image.
3. **Gemini schemas.** Each strict output model is rewritten to the JSON-schema subset Gemini accepts: no `$ref`, `additionalProperties`, `default` or `title`, `nullable` instead of `anyOf null`, and string enums. The answer is still validated against the Pydantic model. A unit test checks every schema against that subset.
4. **Embeddings.** `gemini-embedding-001` returns 3072 dimensions. The engine keeps the first `EMBEDDING_DIM` (768) and L2-normalises them, which is valid for this Matryoshka-trained model. That avoids depending on a `dimensions` parameter in the compatibility API. If the Qdrant collection has another size, it is recreated, because it only holds demo data that can be re-derived.
5. **Missing configuration never crash-loops.** The engine starts without its keys or with placeholder keys and names the problem on `/health`; its internal routes then answer 503. The vector store is optional: without Qdrant, reports are still analysed and chat answers from the chart only. Laravel's `/up` always answers 200 and lists problems. The entrypoint never exits on a config error.
6. **Engine cold start.** Laravel waits up to 120 s, retries once on a platform 502/503 that carries no engine error envelope, and queues a `WarmEngineJob` that pings `/health` until the engine is up. Report analysis retries on the queue (30 s, 120 s). Vercel's Hobby functions stop at 60 s, so the proxy gives up at 55 s with `upstream_timeout`. Laravel still finishes and stores a brief or SOAP draft, so pressing Retry shows it.
7. **"Clinic ownership"** is enforced as role plus own-record policies. The schema has no clinic id, because this is a single clinic. Report files are served to clinic staff, not only to the uploader, because doctors must read what reception uploaded. They sit behind authentication, a policy and random storage keys rather than unguessable URLs.
8. **Report files are stored in Postgres** (`report_blobs`, `bytea`, 10 MB cap), raw, relying on Neon's encryption at rest. The extracted text is encrypted by the application, like the other patient fields. The upload cap went from 20 MB to 10 MB and the PDF page cap from 40 to 30.
9. **Lab values.** On top of the model's extraction, the engine parses `name value unit range` rows from the text. A reference range that isn't printed on the report is dropped, and every value records its page.
10. **Migrations run before `config:cache`** in the entrypoint, so they can use Neon's direct host (`DB_MIGRATE_URL`) while the app uses the pooled one.
11. **The demo reset** deletes every user except super admins and recreates the four demo users with new random passwords. The demo has no super admin: the admin role is `clinic_admin`.
12. **Handed-off demo cases** carry the junior doctor's typed vitals and answers, but no AI summary. Nothing AI-generated is pre-seeded.
13. **The health ping** runs on every first page load, not only on the landing and login pages. That is a superset and simpler.
14. **Dependencies.** Next.js went from 14 to **15.5** with React 19: Next 14 has no patched release for the critical and high advisories `npm audit` reported. Filament was removed because it was installed but unused and booted on every request. `composer update` within the existing constraints cleared every composer advisory. Pillow went to 13.0.0.
15. **No real OCR test here.** There is no Tesseract on the build machine. The OCR code was tested through mocks of `pytesseract`. Two real-Tesseract tests are skipped unless the binary exists, as it does in the Docker image.

---

## 7. Free-tier limits

| Service | Limit that matters | What you will see |
|---|---|---|
| Render (both services) | 512 MB RAM, sleeps after 15 min idle, ~30–60 s cold start, 750 free instance-hours per month per workspace (shared by both services), disk wiped on every restart | the waking banner, and an AI action that needs one Retry after a long idle period |
| Neon | the free plan's compute hours and 0.5 GB storage; compute suspends when idle (sub-second resume) | first query after idle is slightly slower |
| Qdrant Cloud | one small free cluster; clusters unused for a long time get suspended | if chat or report indexing fails with `retrieval_error`, resume the cluster in the Qdrant console |
| Gemini free tier | low requests-per-minute and per-day quotas, which change; see https://ai.google.dev/gemini-api/docs/rate-limits | "The AI is busy on the free tier. Please try again in a minute." |
| Vercel Hobby | functions stop after 60 s; personal, non-commercial use | very slow AI calls answer "took too long", then Retry |

**Gemini data use.** On the free tier, Google may use prompts and responses to improve its products. That is
why the demo holds only fictional patients and the banner says not to enter real information. Use a paid key
or another provider before handling real data.

The daily reset runs at **03:00 Asia/Kolkata**. A sleeping instance misses it, so the entrypoint also resets
when the last reset is more than 24 hours old.

---

## Security

What is protected, and how:
- **Secrets**: all of them come from env vars. Nothing secret is in git or in the frontend bundle. The engine and Laravel fail closed without the shared secret, and the engine compares it in constant time. A scan of the full git history found no real API key. It did find the old placeholder `super-secret-token` and a local Postgres password `password`; both were already removed, and the engine refuses that placeholder.
- **Public surface**: the browser only talks to Vercel. The engine has `/docs` off, every `/internal` route needs `X-Internal-Secret`, and `/health` names missing settings, never values.
- **Input**: typed requests with length limits on every text field. Body caps are enforced by nginx (12 MB), Laravel (413 before parsing; 512 KB for JSON) and the engine (ASGI middleware). Production errors carry no stack trace or path.
- **Abuse limits**: per-IP and per-user limits on login (10/min), demo login (10/min), every write (60/min), uploads (10/min), AI calls (30/min) and generation (10/min), each with a friendly 429. The engine runs at most 2 model calls at once.
- **Files**: the type is checked from the bytes (magic number plus finfo) in Laravel, and again in the engine. Encrypted, corrupt and over-cap PDFs are refused with a clear message, and so are images over the pixel cap (decompression bombs). PDF scripts and attachments are never executed. Files get random storage keys and are downloaded as attachments with the checked type and `nosniff`.
- **Prompt injection**: document, chat and case text goes inside `<document>`, `<sources>` or `<case>` delimiters that the data can't close. The system prompt says it is data. The app never runs tools, SQL or code from model output. AI text is rendered as plain text (no `dangerouslySetInnerHTML`).
- **Web basics**: CORS is pinned to `FRONTEND_URL` (never `*` with credentials). Session cookies are HttpOnly, Secure and SameSite=Lax on the Vercel host, with CSRF on every write. The web app sends CSP, HSTS, `X-Frame-Options: DENY`, nosniff and a Referrer-Policy; the API sends the same headers.
- **Clinical**: AI runs only with consent. Allergy rules are code that doesn't depend on AI or consent. Policies check role and own record on every read. The audit log records who viewed or changed each record and can't be edited.
- **Dependencies**: `composer audit` and `npm audit --omit=dev` report 0 advisories. `pip-audit` reports one Pillow advisory (CVE-2026-137940, in `ImageMath`, which the engine doesn't use) with no fixed release yet.

What is knowingly **not** protected (a demo, not a production clinic):
- Demo sign-in gives anyone any role, by design. Never set `DEMO_MODE=true` with real data.
- Report blobs are not encrypted by the application; this relies on Neon's encryption at rest.
- No antivirus scan of uploads, and no WAF or edge rate limiting in front of Render.
- Gemini's free tier may use prompts to improve Google's products (see above).
- One clinic, no per-doctor case assignment: any doctor can open any patient.
- Rate limits live in the database cache of a single instance; they are not a distributed limiter.

### Rotate a key
- `GEMINI_API_KEY`: delete it in AI Studio, create a new one, update it on Render and redeploy the engine.
- Shared secret: generate a new one, set the engine's `INTERNAL_API_SECRET` and the API's `FASTAPI_INTERNAL_SECRET` to it, and redeploy both.
- `QDRANT_API_KEY`: create a new key in Qdrant Cloud, revoke the old one, then update and redeploy the engine.
- Neon password: reset it in Neon, then update `DB_URL` / `DB_MIGRATE_URL`.
- `APP_KEY`: rotating it makes the encrypted data unreadable. With `DEMO_MODE=true`, run a redeploy and `demo:reset` reseeds.
