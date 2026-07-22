# InboxIQ

**AI-Powered Support Ticket Triage & Auto-Routing System**

A distributed, production-shaped system that combines a Laravel REST API, a Vue.js frontend, and a self-hosted Python/FastAPI machine learning microservice to automatically classify, route, and prioritize customer support tickets in real time.

---

## 1. Project Overview

Every support team runs on the same broken first step: a human has to read every incoming ticket before anything useful can happen to it. Someone has to decide what it's about, how urgent it is, and who should own it — and until that happens, the ticket just sits there. At any real scale, that triage step is where response times quietly go up and where the highest-urgency tickets end up buried in the same queue as "how do I change my email."

**InboxIQ removes that step.** The moment a ticket is submitted, a dedicated NLP microservice classifies its **category**, **urgency**, and **sentiment**, and the ticket is automatically routed to the correct team — before a human ever opens it. Agents see a fully triaged queue from the first second, with the AI's reasoning (confidence scores, not just a label) visible and overridable, and every correction an agent makes is captured as structured feedback for future model improvement.

This isn't a toy classifier bolted onto a CRUD app. InboxIQ is built as **three independently deployable services** — a business-logic API, a machine learning service, and a reactive frontend — communicating over well-defined contracts, each able to fail without taking the others down. That architecture, more than the model itself, is the point of this project: it's a demonstration of how AI features actually get integrated into production systems.

### Core Value Proposition
- **Faster first response** — tickets are routed and prioritized in seconds, not whenever an agent gets to them.
- **Consistent triage** — classification doesn't depend on which agent happens to read the ticket first or how their day is going.
- **A visible, correctable AI** — every prediction carries a confidence score, and every agent override is logged as labeled training data instead of being thrown away.
- **Resilience by design** — the core application keeps working, fully, even if the ML service is slow, unresponsive, or completely offline.

---

## 2. System Architecture

InboxIQ is deliberately **not** a monolith with a `classify()` function bolted onto a controller. It's split into three services, each owning one concern completely:

| Service | Owns | Never Does |
|---|---|---|
| **Laravel API** | Business state — tickets, users, teams, categories, auth, orchestration | Run inference |
| **FastAPI ML Service** | NLP classification — category, urgency, sentiment | Know about Laravel's database, users, or auth |
| **Vue.js SPA** | Presentation and real-time UI | Talk to the ML service directly |

### Why a separate ML microservice instead of a PHP library?

PHP has no mature equivalent to scikit-learn, Hugging Face, or the broader Python data-science ecosystem. Rather than force-fit machine learning into an environment that isn't built for it, InboxIQ treats the model as an **independently deployable service** with its own contract, its own failure modes, and its own scaling profile — architecturally identical to integrating any third-party AI API, except self-hosted, fully inspectable, and free of per-request vendor costs.

### Why this pays off, concretely

- **Independent scaling.** Ticket volume and classification load don't scale together in a predictable ratio. A Docker Swarm/Kubernetes deployment can scale ML service replicas separately from web/API replicas based on queue depth, without touching the Laravel deployment at all.
- **Independent failure domains.** If the ML service crashes, degrades, or is mid-deployment, ticket creation, viewing, and agent workflows are **completely unaffected** — tickets simply fall back to `unclassified` and enter a manual-triage queue. This is enforced structurally (see §4, Robust Error Handling), not just hoped for.
- **Technology freedom.** The model, or even the entire ML approach (classical scikit-learn today, a transformer or a hosted LLM API tomorrow), can be swapped without touching a single line of Laravel or Vue code — because the contract (`POST /classify` in, structured JSON out) never changes.
- **Independent deployability.** The ML service can be redeployed, rolled back, or A/B tested with a second model version behind the same endpoint, with zero coordination required with the web team's release cycle.

### High-Level Architecture Diagram

```mermaid
graph TB
    subgraph Client
        V[Vue.js SPA]
    end

    subgraph "Laravel Core API"
        API[REST API<br/>Controllers + Validation]
        Q[Redis Queue<br/>ClassifyTicketJob]
        DB[(MySQL<br/>tickets, users,<br/>teams, categories)]
        BC[Broadcast<br/>Laravel Echo]
    end

    subgraph "FastAPI ML Microservice"
        ML[NLP Pipeline<br/>TF-IDF + Logistic Regression<br/>+ Sentiment Lexicon]
        LOG[(feedback_log.jsonl)]
    end

    V -- "REST (HTTP)" --> API
    API -- "persist" --> DB
    API -- "dispatch" --> Q
    Q -- "POST /classify<br/>(X-Internal-Api-Key)" --> ML
    ML -- "category, urgency,<br/>sentiment, confidence" --> Q
    Q -- "persist result" --> DB
    API -- "broadcast" --> BC
    BC -- "WebSocket" --> V
    API -- "POST /feedback (async)" --> ML
    ML -- "append" --> LOG
```

### Request Flow at a Glance

```mermaid
sequenceDiagram
    participant C as Customer (Vue)
    participant L as Laravel API
    participant Q as Redis Queue
    participant F as FastAPI (ML Service)
    participant A as Agent (Vue)

    C->>L: POST /api/tickets
    L-->>C: 201 Created (unclassified)
    L->>Q: dispatch ClassifyTicketJob
    Q->>F: POST /classify (authenticated)
    F-->>Q: category, urgency, sentiment, confidence
    Q->>L: persist result + route to team
    L-->>A: broadcast ticket.classified (WebSocket)
    A->>L: PATCH /tickets/{id}/override (optional)
    L->>F: POST /feedback (async, fire-and-forget)
```

---

## 3. Tech Stack

| Layer | Technology | Purpose |
|---|---|---|
| **Backend API** | PHP 8.3, Laravel 11 | Business logic, REST API, auth, orchestration |
| **Frontend** | Vue.js 3, Composition API | Reactive SPA, agent dashboard, ticket kanban |
| **ML Microservice** | Python 3.11, FastAPI | Stateless NLP classification service |
| **ML/NLP** | scikit-learn (TF-IDF + Logistic Regression), lexicon-based sentiment scoring | Category & urgency classification, sentiment analysis |
| **Database** | MySQL 8 | Durable relational storage — tickets, users, teams, categories, audit logs |
| **Queue / Cache** | Redis | Async job processing (`ClassifyTicketJob`), health-check circuit-breaker cache |
| **Real-Time** | Laravel Echo + WebSockets (Reverb/Pusher-protocol compatible) | Live ticket updates pushed to connected clients |
| **Auth** | Laravel Sanctum | Token-based API authentication for agents/admins; optional guest ticket submission |
| **Service-to-Service Auth** | Shared-secret header (`X-Internal-Api-Key`) + Docker network isolation | Defense-in-depth for internal API traffic |
| **Containerization** | Docker / Docker Compose | Reproducible local dev and deployment topology |
| **Validation** | Pydantic v2 (Python), Laravel Form Validation (PHP) | Contract enforcement on both sides of the service boundary |

---

## 4. Core Features

### AI Auto-Classification (Category, Urgency, Sentiment)
Every ticket is run through three independent predictions the instant it's created:
- **Category** — a TF-IDF + Logistic Regression pipeline trained to recognize ticket types (bug report, billing issue, feature request, etc.), driving automatic team routing.
- **Urgency** — a second, independently trained classifier scoring how time-sensitive the ticket is, from `low` to `critical`.
- **Sentiment** — a weighted lexicon-based scorer surfacing customer frustration or satisfaction, so agents can prioritize an angry customer even if the category itself is routine.

Every prediction carries its **own confidence score** rather than one blended number — because a system can be highly confident about *what* a ticket is about while being much less sure about *how urgent* it is, and collapsing that into a single score would hide exactly the information an agent needs.

### Agent Override & the Async Feedback Loop
No classification system is right 100% of the time, and pretending otherwise is how trust in an AI feature erodes. Agents can override any AI-assigned category or urgency directly from the ticket view. That correction:
1. Updates the ticket immediately (`classification_source: agent_override`).
2. Is written to a permanent, append-only `ticket_classifications` audit log — capturing **both** the model's original prediction and the human correction side by side.
3. Is forwarded to the ML service's `/feedback` endpoint **asynchronously**, via `dispatch(...)->afterResponse()` — the agent's UI never waits on that network call, and a slow or failed feedback call never blocks or errors their action.

That audit log is exactly the dataset a future retraining pipeline would consume — the architecture already anticipates the model improving over time from real agent corrections, even though full automated retraining is intentionally out of MVP scope.

### Real-Time Event Broadcasting
The moment a ticket is classified — whether by the AI or by an agent override — a `TicketClassified` event broadcasts on two private WebSocket channels:
- `tickets.{uuid}` — for anyone with that specific ticket open.
- `teams.{team_id}` — for an agent's kanban board to update live when a *new* ticket lands in their queue, with no ticket detail view open at all.

This eliminates polling entirely: an agent watching their dashboard sees a ticket move from "awaiting classification" to fully routed and badged in real time, with no page refresh.

### Robust Error Handling and Retry Mechanisms
Distributed systems fail in the middle, not just at the edges — and this system is built assuming that will happen:
- **Ticket creation never blocks on the ML call.** Classification always happens asynchronously via a queued job; a slow or down ML service degrades classification latency, never the core create-ticket experience.
- **Queued retries with exponential-style backoff** (`5s → 15s → 60s`) on `ClassifyTicketJob` absorb transient failures — a container restart, a brief network blip — without any manual intervention.
- **A cache-based circuit breaker**: once the ML service is detected as unreachable, subsequent jobs skip the HTTP round-trip entirely for a cooldown window instead of each independently waiting out its own timeout and hammering a service that's already known to be down.
- **Guaranteed terminal state.** If every retry is exhausted, the ticket is explicitly marked `unclassified` and falls into a manual-triage view — it never gets silently lost or left in an ambiguous state.
- **Defense-in-depth authentication** between services: the ML service is unreachable from outside the Docker network by design, with a constant-time shared-secret header comparison as a second layer on top of that network isolation.

---

## 5. Data Flow & Lifecycle

1. **Submission.** A customer (authenticated or guest) submits a ticket via `POST /api/tickets`. Laravel validates the input, persists the ticket with `classification_source: unclassified`, and returns `201 Created` immediately.
2. **Async dispatch.** Laravel dispatches `ClassifyTicketJob` onto a Redis-backed queue. The customer-facing request has already completed — this step happens entirely off that request/response cycle.
3. **Classification call.** A queue worker picks up the job and calls the FastAPI service's `POST /classify`, authenticated via a shared-secret header over the internal Docker network, with the ticket's subject and body.
4. **Inference.** FastAPI runs the ticket text through the category and urgency pipelines and the sentiment scorer, returning structured predictions with per-field confidence scores — typically in well under 100ms.
5. **Persistence & routing.** The worker resolves the predicted category to its default team, updates the ticket (category, urgency, sentiment, team, confidence, `classification_source: ai`), and writes a permanent record to the `ticket_classifications` audit log.
6. **Real-time push.** Laravel broadcasts `TicketClassified` on the ticket's and team's private channels. Any connected Vue client watching either channel updates instantly via WebSocket — the ticket board and detail view never need to poll.
7. **Human-in-the-loop correction (optional).** An agent reviewing the ticket can override the category and/or urgency. Laravel persists the correction, logs it as a second `ticket_classifications` entry (`source: agent_feedback`) explicitly linked to the original AI prediction, and re-broadcasts the update.
8. **Feedback capture.** In parallel, and without making the agent wait, Laravel forwards the correction to FastAPI's `/feedback` endpoint, which appends it to a structured, append-only log (`feedback_log.jsonl`). This is the raw material a future retraining job would read — every correction is preserved with full context (original prediction, what changed, who changed it, and why) rather than overwriting the model's original guess and losing the signal.
9. **Resilient fallback.** At any point in steps 2–4, if the ML service is unreachable, the job retries with backoff and — if every attempt fails — leaves the ticket clearly marked `unclassified` for manual triage, rather than failing silently or crashing the request pipeline.

---

## 6. Next Steps

The backend foundation — Laravel API, MySQL schema, queue-based orchestration, and the FastAPI ML microservice — is complete and independently testable today via `php artisan test`, `pytest`, and direct API calls with `curl`/Postman.

**Up next: the Vue.js frontend**, which will complete the full-stack vision:
- A customer-facing ticket submission form.
- An agent kanban board with live, WebSocket-driven updates (no polling).
- A ticket detail view surfacing AI confidence scores with an inline override UI.
- A lightweight analytics view (tickets by category/urgency over time) to demonstrate the system's output at a glance.

Longer-term extensions under consideration: swapping the classical ML pipeline for a transformer-based model behind the same `/classify` contract, an automated retraining job consuming the `/feedback` audit log, and a TLS-terminated production deployment via Docker Compose behind a reverse proxy.

---

## Project Status

| Component | Status |
|---|---|
| Laravel core API (models, migrations, controllers) | ✅ Complete |
| FastAPI ML microservice (`/classify`, `/feedback`, `/health`) | ✅ Complete |
| Service-to-service auth & resilience (retries, circuit breaker) | ✅ Complete |
| Real-time broadcasting (`TicketClassified`) | ✅ Complete |
| Database seeders & factories | ✅ Complete |
| Vue.js frontend | 🔜 In progress |
| Automated model retraining pipeline | 📋 Planned |

---

*Built by Adnan Ajour as a demonstration of full-stack system design bridging traditional web development (Laravel/Vue) with applied machine learning (Python/scikit-learn) — architected the way a production AI feature actually gets integrated into an existing business system, not as a bolt-on demo.*
