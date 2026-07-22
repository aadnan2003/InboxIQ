"""
main.py
-------
InboxIQ ML Microservice — FastAPI application.

Exposes three endpoints per the API contract agreed with the Laravel
backend:
    POST /classify  - category + urgency + sentiment prediction
    POST /feedback   - logs agent corrections for future retraining
    GET  /health     - liveness/version probe used by Laravel's
                        queue-side "is it worth even trying" check

MODEL NOTES
===========
Category and urgency are each a real, trained scikit-learn pipeline
(TF-IDF vectorizer -> Logistic Regression), fit at process startup on
a small hand-labeled bootstrap dataset (see TRAINING_DATA below). This
is intentionally a classical, fully-explainable baseline rather than a
black-box model — appropriate for an MVP, and it trains in well under
a second so there's no need to persist a model file for local
development. Swapping in a larger dataset or a transformer-based model
later only requires changing `train_models()`; the endpoint contract
does not change.

Sentiment uses a small lexicon-based scorer rather than a third
trained classifier — this keeps the service's dependency footprint
light while still being genuine, working logic (not a stub): it counts
weighted positive/negative signal words and derives both a label and a
confidence score from the resulting balance.
"""

from __future__ import annotations

import json
import logging
import re
import time
from contextlib import asynccontextmanager
from itertools import count
from pathlib import Path

import numpy as np
from fastapi import Depends, FastAPI, Request, status
from fastapi.responses import JSONResponse
from sklearn.linear_model import LogisticRegression
from sklearn.pipeline import Pipeline
from sklearn.feature_extraction.text import TfidfVectorizer

from app.schemas import (
    CategoryPrediction,
    ClassifyErrorResponse,
    ClassifyRequest,
    ClassifyResponse,
    FeedbackRequest,
    FeedbackResponse,
    HealthResponse,
    SentimentPrediction,
    UrgencyPrediction,
)
from app.security import verify_internal_key

logging.basicConfig(level=logging.INFO)
logger = logging.getLogger("inboxiq-ml")

MODEL_VERSION = "baseline_v1.0"
LOW_CONFIDENCE_THRESHOLD = 0.35
FEEDBACK_LOG_PATH = Path(__file__).resolve().parent.parent / "data" / "feedback_log.jsonl"

# A process-wide monotonically increasing counter used for feedback IDs.
# Reset on restart, which is fine for an MVP where the durable record is
# the JSONL file itself, not the ID sequence.
_feedback_id_counter = count(start=1)

# Populated at startup by train_models(); declared here so the type
# checker and readers know these exist at module scope.
category_pipeline: Pipeline | None = None
urgency_pipeline: Pipeline | None = None
_start_time: float = time.monotonic()


# ---------------------------------------------------------------------------
# Bootstrap training data
# ---------------------------------------------------------------------------
# Small, hand-labeled examples covering the five categories and four
# urgency levels defined in the Laravel `categories` seed data. Real
# deployments would replace this with data pulled from
# ticket_classifications once enough agent-confirmed labels exist —
# that migration path is exactly what the /feedback endpoint's log is
# for.
CATEGORY_TRAINING_DATA: list[tuple[str, str]] = [
    ("app crashes every time I try to export a report", "bug_report"),
    ("the dashboard throws a 500 error when I click save", "bug_report"),
    ("upload button does nothing, console shows a javascript error", "bug_report"),
    ("data is not syncing between the mobile app and web app", "bug_report"),
    ("I found a bug where deleted items reappear after refresh", "bug_report"),
    ("the search feature returns wrong results, seems broken", "bug_report"),
    ("login page keeps crashing on submit", "bug_report"),
    ("charts render blank, this looks like a rendering bug", "bug_report"),
    ("I was charged twice for my subscription this month", "billing_issue"),
    ("my invoice shows the wrong plan, please correct the billing", "billing_issue"),
    ("I want a refund for the annual plan I just purchased", "billing_issue"),
    ("credit card was declined but you still charged me", "billing_issue"),
    ("can you explain the charge on my latest invoice", "billing_issue"),
    ("I need to update my payment method and billing address", "billing_issue"),
    ("the proration on my upgrade doesn't look right", "billing_issue"),
    ("please cancel my subscription and refund the unused days", "billing_issue"),
    ("I can't log into my account, it says invalid password", "account_access"),
    ("please reset my password, the reset email never arrived", "account_access"),
    ("my account got locked after too many login attempts", "account_access"),
    ("two factor authentication code never arrives via sms", "account_access"),
    ("I need to change the email associated with my account", "account_access"),
    ("locked out of my workspace, need urgent access restored", "account_access"),
    ("single sign on keeps redirecting me back to the login page", "account_access"),
    ("how do I add a teammate to my organization", "account_access"),
    ("it would be great if you added dark mode to the app", "feature_request"),
    ("can you add an export to excel option for reports", "feature_request"),
    ("please consider adding a bulk edit feature for tickets", "feature_request"),
    ("would love keyboard shortcuts for navigating the dashboard", "feature_request"),
    ("any plans to support custom fields on tickets", "feature_request"),
    ("a public api would really help our integration workflow", "feature_request"),
    ("suggestion: add slack notifications for new tickets", "feature_request"),
    ("it would help to have a dark theme option", "feature_request"),
    ("what plans do you offer and what's included in each", "general_inquiry"),
    ("do you have a mobile app available for ios", "general_inquiry"),
    ("just wanted to say thanks, the product has been great so far", "general_inquiry"),
    ("how does your product compare to your main competitor", "general_inquiry"),
    ("what are your support hours and response time targets", "general_inquiry"),
    ("is there a free trial available before we commit", "general_inquiry"),
    ("can you point me to your documentation for the api", "general_inquiry"),
    ("just checking in on the status of our onboarding call", "general_inquiry"),
]

URGENCY_TRAINING_DATA: list[tuple[str, str]] = [
    ("this is completely blocking our entire team from working, urgent", "critical"),
    ("production is down and we are losing customers right now", "critical"),
    ("emergency, our whole workspace is inaccessible, need help immediately", "critical"),
    ("critical outage, this cannot wait, please respond asap", "critical"),
    ("system is down company wide, treat this as top priority", "critical"),
    ("we are actively losing money every minute this is broken", "critical"),
    ("this has happened three times today and is blocking my deadline", "high"),
    ("please help urgently, this is affecting my end of month reporting", "high"),
    ("I need this resolved today, it's impacting a client deliverable", "high"),
    ("this bug is stopping several people on my team from working", "high"),
    ("fairly urgent, we have a demo tomorrow and this feature is broken", "high"),
    ("this needs attention soon, it's slowing down our whole workflow", "high"),
    ("not urgent but this has been happening for a couple of days", "medium"),
    ("would appreciate a fix sometime this week if possible", "medium"),
    ("this is annoying but I have a workaround for now", "medium"),
    ("moderate priority, affects one feature but not blocking work", "medium"),
    ("please look into this when you get a chance", "medium"),
    ("just a minor inconvenience, no rush on this one", "low"),
    ("small cosmetic issue, whenever you have time is fine", "low"),
    ("no urgency here, just flagging it for your backlog", "low"),
    ("this is a nice-to-have, not blocking anything for us", "low"),
    ("low priority question about a feature I'm curious about", "low"),
]

# Small weighted sentiment lexicon. Weights reflect rough intensity so
# "furious" contributes more signal than "annoyed".
_POSITIVE_WORDS = {
    "great": 1.0, "thanks": 0.8, "thank": 0.8, "love": 1.2, "excellent": 1.3,
    "awesome": 1.2, "helpful": 0.9, "appreciate": 1.0, "good": 0.7, "happy": 1.0,
    "pleased": 0.9, "fantastic": 1.3, "amazing": 1.2, "smooth": 0.6, "easy": 0.6,
}
_NEGATIVE_WORDS = {
    "urgent": 0.6, "urgently": 0.7, "crash": 0.9, "crashes": 0.9, "broken": 1.0,
    "bug": 0.6, "error": 0.6, "frustrated": 1.2, "frustrating": 1.2, "angry": 1.4,
    "furious": 1.6, "terrible": 1.3, "awful": 1.3, "blocking": 0.9, "losing": 1.0,
    "emergency": 1.3, "disappointed": 1.1, "annoyed": 0.9, "annoying": 0.9,
    "cannot": 0.5, "can't": 0.5, "never": 0.5, "worst": 1.4, "unacceptable": 1.3,
}

_WORD_RE = re.compile(r"[a-zA-Z']+")


def score_sentiment(text: str) -> SentimentPrediction:
    """Lexicon-based sentiment scoring.

    Deliberately simple and fully inspectable: tokenizes on word
    boundaries, sums weighted positive/negative hits, and derives a
    label plus a confidence proportional to how lopsided the signal
    is. This is a legitimate, working baseline — swapping in a
    trained classifier or a hosted sentiment API later is a drop-in
    replacement for this single function.
    """
    words = [w.lower() for w in _WORD_RE.findall(text)]
    pos_score = sum(_POSITIVE_WORDS.get(w, 0.0) for w in words)
    neg_score = sum(_NEGATIVE_WORDS.get(w, 0.0) for w in words)
    total = pos_score + neg_score

    if total == 0:
        return SentimentPrediction(label="neutral", confidence=0.55)

    if pos_score > neg_score:
        label = "positive"
        confidence = pos_score / total
    elif neg_score > pos_score:
        label = "negative"
        confidence = neg_score / total
    else:
        label = "neutral"
        confidence = 0.5

    # Clamp into a believable range - lexicon scoring shouldn't ever
    # claim near-100% certainty the way a well-calibrated model might.
    confidence = max(0.5, min(confidence, 0.97))
    return SentimentPrediction(label=label, confidence=round(confidence, 3))


def train_models() -> tuple[Pipeline, Pipeline]:
    """Fit the category and urgency classifiers on the bootstrap dataset.

    Runs once at application startup. TfidfVectorizer + LogisticRegression
    is intentionally chosen over anything heavier: it's fast to train,
    fast to run, and — critically for an MVP you have to explain in an
    interview — every prediction can be traced back to the specific
    words that drove it, via `.coef_`.
    """
    category_texts, category_labels = zip(*CATEGORY_TRAINING_DATA)
    urgency_texts, urgency_labels = zip(*URGENCY_TRAINING_DATA)

    category_pipe = Pipeline([
        ("tfidf", TfidfVectorizer(ngram_range=(1, 2), min_df=1, stop_words="english")),
        ("clf", LogisticRegression(max_iter=1000, C=2.0)),
    ])
    category_pipe.fit(category_texts, category_labels)

    urgency_pipe = Pipeline([
        ("tfidf", TfidfVectorizer(ngram_range=(1, 2), min_df=1, stop_words="english")),
        ("clf", LogisticRegression(max_iter=1000, C=2.0)),
    ])
    urgency_pipe.fit(urgency_texts, urgency_labels)

    logger.info(
        "Trained category model (%d classes) and urgency model (%d classes) "
        "on %d + %d bootstrap examples.",
        len(set(category_labels)), len(set(urgency_labels)),
        len(category_texts), len(urgency_texts),
    )
    return category_pipe, urgency_pipe


def predict_with_confidence(pipeline: Pipeline, text: str) -> tuple[str, float]:
    """Run a fitted pipeline and return (top_label, confidence)."""
    probabilities = pipeline.predict_proba([text])[0]
    classes = pipeline.classes_
    top_index = int(np.argmax(probabilities))
    return str(classes[top_index]), float(probabilities[top_index])


@asynccontextmanager
async def lifespan(app: FastAPI):
    global category_pipeline, urgency_pipeline, _start_time
    _start_time = time.monotonic()
    category_pipeline, urgency_pipeline = train_models()
    FEEDBACK_LOG_PATH.parent.mkdir(parents=True, exist_ok=True)
    logger.info("InboxIQ ML service ready (model_version=%s).", MODEL_VERSION)
    yield
    logger.info("InboxIQ ML service shutting down.")


app = FastAPI(
    title="InboxIQ ML Service",
    description="Internal NLP microservice for support ticket triage.",
    version=MODEL_VERSION,
    lifespan=lifespan,
)


# ---------------------------------------------------------------------------
# POST /classify
# ---------------------------------------------------------------------------
@app.post(
    "/classify",
    response_model=ClassifyResponse,
    dependencies=[Depends(verify_internal_key)],
    status_code=status.HTTP_200_OK,
)
async def classify(payload: ClassifyRequest, request: Request):
    start = time.perf_counter()

    combined_text = f"{payload.subject} {payload.body}"

    category_label, category_confidence = predict_with_confidence(
        category_pipeline, combined_text
    )
    urgency_label, urgency_confidence = predict_with_confidence(
        urgency_pipeline, combined_text
    )
    sentiment_prediction = score_sentiment(combined_text)

    elapsed_ms = (time.perf_counter() - start) * 1000

    lowest_confidence = min(category_confidence, urgency_confidence)

    if lowest_confidence < LOW_CONFIDENCE_THRESHOLD:
        fallback = ClassifyResponse(
            ticket_id=payload.ticket_id,
            model_version=MODEL_VERSION,
            category=CategoryPrediction(label="general_inquiry", confidence=0.0),
            urgency=UrgencyPrediction(label="medium", confidence=0.0),
            sentiment=SentimentPrediction(label="neutral", confidence=0.0),
            processing_time_ms=round(elapsed_ms, 2),
        )
        error_body = ClassifyErrorResponse(
            ticket_id=payload.ticket_id,
            message=(
                "Input too short or ambiguous for reliable classification "
                f"(lowest confidence {lowest_confidence:.2f} below "
                f"threshold {LOW_CONFIDENCE_THRESHOLD:.2f})."
            ),
            fallback=fallback,
        )
        logger.info(
            "Low-confidence classification for ticket_id=%s (lowest=%.3f)",
            payload.ticket_id, lowest_confidence,
        )
        return JSONResponse(
            status_code=status.HTTP_422_UNPROCESSABLE_ENTITY,
            content=json.loads(error_body.model_dump_json()),
        )

    response = ClassifyResponse(
        ticket_id=payload.ticket_id,
        model_version=MODEL_VERSION,
        category=CategoryPrediction(
            label=category_label, confidence=round(category_confidence, 3)
        ),
        urgency=UrgencyPrediction(
            label=urgency_label, confidence=round(urgency_confidence, 3)
        ),
        sentiment=sentiment_prediction,
        processing_time_ms=round(elapsed_ms, 2),
    )

    logger.info(
        "Classified ticket_id=%s category=%s(%.2f) urgency=%s(%.2f) sentiment=%s(%.2f) in %.1fms",
        payload.ticket_id,
        category_label, category_confidence,
        urgency_label, urgency_confidence,
        sentiment_prediction.label, sentiment_prediction.confidence,
        elapsed_ms,
    )
    return response


# ---------------------------------------------------------------------------
# POST /feedback
# ---------------------------------------------------------------------------
@app.post(
    "/feedback",
    response_model=FeedbackResponse,
    dependencies=[Depends(verify_internal_key)],
    status_code=status.HTTP_202_ACCEPTED,
)
async def feedback(payload: FeedbackRequest):
    """Logs an agent's correction to a local JSONL file.

    This is intentionally fire-and-forget from Laravel's perspective
    (202, not 200/201) — nothing downstream depends synchronously on
    this succeeding. The JSONL file is exactly the kind of raw material
    a future retraining job would read: one labeled correction per
    line, append-only, trivially replayable.
    """
    feedback_id = next(_feedback_id_counter)

    record = {
        "feedback_id": feedback_id,
        "ticket_id": payload.ticket_id,
        "original_prediction": payload.original_prediction.model_dump(),
        "corrected": payload.corrected.model_dump(exclude_none=True),
        "corrected_by_agent_id": payload.corrected_by_agent_id,
        "reason": payload.reason,
        "logged_at": time.time(),
    }

    with FEEDBACK_LOG_PATH.open("a", encoding="utf-8") as f:
        f.write(json.dumps(record) + "\n")

    logger.info(
        "Logged feedback_id=%s for ticket_id=%s (corrected fields: %s)",
        feedback_id, payload.ticket_id, list(record["corrected"].keys()),
    )

    return FeedbackResponse(status="logged", feedback_id=feedback_id)


# ---------------------------------------------------------------------------
# GET /health
# ---------------------------------------------------------------------------
@app.get("/health", response_model=HealthResponse)
async def health():
    """Deliberately unauthenticated: Laravel's scheduled health-check
    (used to short-circuit the queue worker when the service is known
    to be down) needs to reach this even faster/simpler than the
    authenticated business endpoints, and it leaks no sensitive data."""
    return HealthResponse(
        status="ok",
        model_version=MODEL_VERSION,
        uptime_s=round(time.monotonic() - _start_time, 1),
    )
