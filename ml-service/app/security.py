"""
security.py
------------
Service-to-service authentication for the InboxIQ ML microservice.

This service is never exposed publicly: in docker-compose it sits on
the internal bridge network with no published host port, so network
isolation is the primary defense. The shared-secret header below is
defense-in-depth on top of that — it also gives us a fast, explicit
401 in local development when the two services' env files drift out
of sync, instead of a confusing downstream failure.

The secret is read once at import time so a missing/misconfigured
environment variable fails loudly at process startup rather than on
the first real request.
"""

import os
import hmac

from dotenv import load_dotenv
from fastapi import Header, HTTPException, status

# Loaded here (rather than only relying on run.sh exporting the .env
# file) so `uvicorn app.main:app` also works if invoked directly, e.g.
# from an IDE run configuration that doesn't go through run.sh.
load_dotenv()

_INTERNAL_API_KEY = os.environ.get("INTERNAL_API_KEY")

if not _INTERNAL_API_KEY:
    # Fail fast: an ML service that silently accepts unauthenticated
    # requests because a secret wasn't configured is worse than a
    # service that refuses to start at all.
    raise RuntimeError(
        "INTERNAL_API_KEY environment variable is not set. "
        "The ML service refuses to start without it."
    )


async def verify_internal_key(x_internal_api_key: str = Header(...)) -> None:
    """FastAPI dependency that guards every internal endpoint.

    Uses hmac.compare_digest instead of a plain '==' comparison to
    avoid leaking timing information about how much of the secret the
    caller got right (a standard precaution for any secret comparison,
    even on an internal network).
    """
    if not hmac.compare_digest(x_internal_api_key, _INTERNAL_API_KEY):
        raise HTTPException(
            status_code=status.HTTP_401_UNAUTHORIZED,
            detail="Invalid or missing internal API key",
        )
