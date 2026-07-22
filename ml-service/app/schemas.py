"""
schemas.py
----------
Pydantic v2 models for the InboxIQ ML microservice.

These models are the literal, enforced implementation of the API
contract agreed with the Laravel side (see docs/api-contract.md in the
main repo). Keeping request/response shapes centralized here — rather
than inlined in main.py — means FastAPI's auto-generated OpenAPI docs
(/docs) stay in sync with the contract automatically, and any future
drift between Laravel's expectations and this service's actual
responses shows up immediately as a validation error instead of a
silent bug.
"""

from __future__ import annotations

from typing import Literal, Optional
from pydantic import BaseModel, Field, field_validator


# ---------------------------------------------------------------------------
# /classify
# ---------------------------------------------------------------------------
class ClassifyMetadata(BaseModel):
    """Optional, forward-compatible metadata. Not used by the MVP model,
    but part of the envelope so future signals (customer tier, locale,
    channel) can be added without a breaking contract change."""

    customer_tier: Optional[str] = None
    locale: Optional[str] = None


class ClassifyRequest(BaseModel):
    ticket_id: int = Field(..., gt=0)
    subject: str = Field(..., min_length=1, max_length=255)
    body: str = Field(..., min_length=1, max_length=10_000)
    metadata: Optional[ClassifyMetadata] = None

    @field_validator("subject", "body")
    @classmethod
    def strip_and_require_nonblank(cls, value: str) -> str:
        stripped = value.strip()
        if not stripped:
            raise ValueError("must not be blank or whitespace-only")
        return stripped


class CategoryPrediction(BaseModel):
    label: str
    confidence: float = Field(..., ge=0.0, le=1.0)


class UrgencyPrediction(BaseModel):
    label: Literal["low", "medium", "high", "critical"]
    confidence: float = Field(..., ge=0.0, le=1.0)


class SentimentPrediction(BaseModel):
    label: Literal["positive", "neutral", "negative"]
    confidence: float = Field(..., ge=0.0, le=1.0)


class ClassifyResponse(BaseModel):
    ticket_id: int
    model_version: str
    category: CategoryPrediction
    urgency: UrgencyPrediction
    sentiment: SentimentPrediction
    processing_time_ms: float


class ClassifyErrorResponse(BaseModel):
    """Returned with HTTP 422 when the input is too short/ambiguous for a
    confident prediction. Always carries a usable fallback so Laravel
    never has to special-case a completely empty result."""

    ticket_id: int
    error: Literal["low_confidence"] = "low_confidence"
    message: str
    fallback: ClassifyResponse | None = None


# ---------------------------------------------------------------------------
# /feedback
# ---------------------------------------------------------------------------
class OriginalPrediction(BaseModel):
    category: str
    urgency: str
    sentiment: str
    confidence: float = Field(..., ge=0.0, le=1.0)


class CorrectedFields(BaseModel):
    """Only the fields the agent actually changed are present here.
    Distinguishing 'not sent' from 'confirmed unchanged' matters if this
    log is ever used to build a retraining dataset."""

    category: Optional[str] = None
    urgency: Optional[Literal["low", "medium", "high", "critical"]] = None
    sentiment: Optional[Literal["positive", "neutral", "negative"]] = None


class FeedbackRequest(BaseModel):
    ticket_id: int = Field(..., gt=0)
    original_prediction: OriginalPrediction
    corrected: CorrectedFields
    corrected_by_agent_id: int = Field(..., gt=0)
    reason: Optional[str] = Field(default=None, max_length=500)


class FeedbackResponse(BaseModel):
    status: Literal["logged"] = "logged"
    feedback_id: int


# ---------------------------------------------------------------------------
# /health
# ---------------------------------------------------------------------------
class HealthResponse(BaseModel):
    status: Literal["ok"] = "ok"
    model_version: str
    uptime_s: float
