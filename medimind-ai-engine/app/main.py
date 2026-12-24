import asyncio
import time
import uuid
from contextlib import asynccontextmanager

from fastapi import FastAPI, Request
from fastapi.exceptions import RequestValidationError
from fastapi.responses import JSONResponse

from app.api.container import Services, build_services
from app.api.routes import probes, router
from app.core.config import Settings, get_settings
from app.core.errors import AppError, RequestTooLarge
from app.core.logging import configure_logging, get_logger, request_id_var
from app.llm.gateway import check_model_available

log = get_logger("http")

_INGEST_PATH = "/internal/v1/reports/ingest"
_MULTIPART_OVERHEAD = 256 * 1024


def _envelope(status: int, code: str, message: str, details: list | None = None) -> JSONResponse:
    body: dict = {"error": {"code": code, "message": message, "request_id": request_id_var.get()}}
    if details:
        body["error"]["details"] = details
    return JSONResponse(status_code=status, content=body)


class BodySizeLimit:
    """ASGI middleware: cap request bodies before they are read into memory.

    Content-Length is checked up front; chunked bodies are counted as they stream in. Uploads may be
    MAX_UPLOAD_BYTES (+ multipart overhead); every other route gets MAX_JSON_BODY_BYTES.
    """

    def __init__(self, app, settings: Settings):
        self.app = app
        self.upload_limit = settings.MAX_UPLOAD_BYTES + _MULTIPART_OVERHEAD
        self.json_limit = settings.MAX_JSON_BODY_BYTES

    async def __call__(self, scope, receive, send):
        if scope["type"] != "http":
            return await self.app(scope, receive, send)
        limit = self.upload_limit if scope.get("path") == _INGEST_PATH else self.json_limit
        headers = dict(scope.get("headers") or [])
        declared = headers.get(b"content-length")
        if declared is not None and declared.isdigit() and int(declared) > limit:
            return await _too_large(send)

        received = 0
        too_large = False

        async def limited_receive():
            nonlocal received, too_large
            message = await receive()
            if message["type"] == "http.request":
                received += len(message.get("body", b""))
                if received > limit:
                    too_large = True
                    raise RequestTooLarge()
            return message

        try:
            await self.app(scope, limited_receive, send)
        except RequestTooLarge:
            if too_large:
                await _too_large(send)
            else:
                raise


async def _too_large(send) -> None:
    response = _envelope(413, RequestTooLarge.code, RequestTooLarge.public_message)
    await send({"type": "http.response.start", "status": 413, "headers": [
        (b"content-type", b"application/json"), (b"content-length", str(len(response.body)).encode())]})
    await send({"type": "http.response.body", "body": response.body})


def create_app(services: Services | None = None, settings: Settings | None = None) -> FastAPI:
    settings = settings or (services.settings if services is not None else get_settings())

    @asynccontextmanager
    async def lifespan(app: FastAPI):
        if services is not None:
            app.state.services = services
        else:
            configure_logging(settings.LOG_LEVEL)
            for problem in settings.problems():
                log.warning("config_problem", extra={"problem": problem})
            svc = build_services(settings)
            app.state.services = svc
            await svc.store.startup()

            async def model_check():
                svc.status["model_available"] = await check_model_available(svc.llm, settings.llm_model)

            app.state.model_check = asyncio.create_task(model_check())  # never delays startup
        yield

    docs = settings.ENGINE_DOCS
    app = FastAPI(
        title="MediMind AI Engine", version="2.1.0", lifespan=lifespan,
        docs_url="/docs" if docs else None, redoc_url="/redoc" if docs else None,
        openapi_url="/openapi.json" if docs else None,
    )

    @app.middleware("http")
    async def request_context(request: Request, call_next):
        rid = request.headers.get("x-request-id") or uuid.uuid4().hex
        token = request_id_var.set(rid[:64])
        started = time.monotonic()
        try:
            response = await call_next(request)
        finally:
            request_id_var.reset(token)
        response.headers["X-Request-ID"] = rid[:64]
        response.headers["X-Content-Type-Options"] = "nosniff"
        response.headers["Cache-Control"] = "no-store"
        log.info("http_request", extra={
            "method": request.method, "path": request.url.path, "status": response.status_code,
            "ms": int((time.monotonic() - started) * 1000), "request_id": rid[:64],
        })
        return response

    @app.exception_handler(AppError)
    async def app_error(_: Request, exc: AppError):
        if exc.status_code >= 500:
            log.error("app_error", extra={"code": exc.code})
        return _envelope(exc.status_code, exc.code, exc.message)

    @app.exception_handler(RequestValidationError)
    async def validation_error(_: Request, exc: RequestValidationError):
        # Report where it failed, never echo the submitted values (they may be clinical text).
        details = [{"field": ".".join(str(p) for p in e["loc"] if p != "body"), "issue": e["type"]} for e in exc.errors()]
        return _envelope(422, "validation_error", "The request is invalid.", details)

    @app.exception_handler(Exception)
    async def unhandled(_: Request, exc: Exception):
        log.error("unhandled_exception", extra={"error_type": type(exc).__name__})
        return _envelope(500, "internal_error", "An internal error occurred.")

    app.include_router(probes)
    app.include_router(router)
    app.add_middleware(BodySizeLimit, settings=settings)
    return app


app = create_app()
