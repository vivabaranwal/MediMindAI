# MediMind AI engine. Runs on a Render free web service (512 MB RAM) and in docker compose.
# Memory budget: no torch, no local models. Chat and embeddings go to the Gemini (or OpenAI) API;
# only OCR runs locally, one page at a time.
FROM python:3.12-slim

ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    PIP_NO_CACHE_DIR=1 \
    PIP_DISABLE_PIP_VERSION_CHECK=1 \
    # Every cache a library may want to write goes to /tmp (the image itself is read-only to the app user).
    HOME=/tmp \
    XDG_CACHE_HOME=/tmp/.cache \
    OMP_THREAD_LIMIT=1

# Tesseract for local OCR: English + Hindi, plus OSD (orientation detection, pulled in by tesseract-ocr).
# Scans never leave this container; only the extracted text goes to the model.
RUN apt-get update && apt-get install -y --no-install-recommends \
        tesseract-ocr tesseract-ocr-eng tesseract-ocr-hin tesseract-ocr-osd \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app

COPY requirements.txt .
RUN pip install -r requirements.txt

COPY app ./app

# Non-root (uid 1000).
RUN useradd --uid 1000 --no-create-home --shell /usr/sbin/nologin medimind
USER 1000

# Render sets PORT (10000 by default); compose uses 8080.
ENV PORT=8080
EXPOSE 8080

HEALTHCHECK --interval=30s --timeout=5s --start-period=40s --retries=5 \
    CMD python -c "import os,urllib.request; urllib.request.urlopen(f'http://127.0.0.1:{os.environ.get(\"PORT\",\"8080\")}/health', timeout=4)"

# One worker keeps memory flat on 512 MB; the asyncio semaphore bounds concurrent model calls.
CMD ["sh", "-c", "exec uvicorn app.main:app --host 0.0.0.0 --port ${PORT:-8080} --workers 1 --proxy-headers --forwarded-allow-ips='*' --timeout-keep-alive 75 --no-server-header"]
