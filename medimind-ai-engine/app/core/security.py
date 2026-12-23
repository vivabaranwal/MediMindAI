import hmac

from fastapi import Header

from app.core.config import get_settings
from app.core.errors import EngineNotConfigured, UnauthorizedError


async def require_internal_secret(x_internal_secret: str = Header(default="")) -> None:
    expected = get_settings().INTERNAL_API_SECRET
    if not expected:
        # Fail closed: with no secret configured nobody can call the internal routes.
        raise EngineNotConfigured()
    # Constant-time comparison: the response time says nothing about how much of the secret matched.
    if not hmac.compare_digest(x_internal_secret.encode(), expected.encode()):
        raise UnauthorizedError()
