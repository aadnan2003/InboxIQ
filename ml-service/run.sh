#!/usr/bin/env bash
#
# InboxIQ ML Service — local development runner.
#
# Creates/reuses a virtualenv, installs dependencies, generates a local
# .env with a random INTERNAL_API_KEY if one doesn't exist yet, and
# starts uvicorn with hot reload. Run this from anywhere; it always
# operates relative to its own location.
#
# Usage:
#   ./run.sh
#
# The service will be available at http://localhost:8000, with
# interactive API docs at http://localhost:8000/docs.

set -euo pipefail

cd "$(dirname "$0")"

PYTHON_BIN="${PYTHON_BIN:-python3}"
VENV_DIR=".venv"
PORT="${PORT:-8000}"

if [ ! -d "$VENV_DIR" ]; then
    echo "Creating virtual environment in $VENV_DIR ..."
    "$PYTHON_BIN" -m venv "$VENV_DIR"
fi

# shellcheck source=/dev/null
source "$VENV_DIR/bin/activate"

echo "Installing dependencies from requirements.txt ..."
pip install -q --upgrade pip
pip install -q -r requirements.txt

if [ ! -f ".env" ]; then
    echo "No .env found — generating one with a fresh INTERNAL_API_KEY."
    echo "IMPORTANT: copy this same value into Laravel's ML_SERVICE_API_KEY"
    echo "so the two services can authenticate with each other."
    GENERATED_KEY="$("$PYTHON_BIN" -c 'import secrets; print(secrets.token_hex(32))')"
    {
        echo "INTERNAL_API_KEY=${GENERATED_KEY}"
    } > .env
    echo "Generated INTERNAL_API_KEY=${GENERATED_KEY}"
fi

mkdir -p data  # for feedback_log.jsonl, written by app/main.py's /feedback endpoint

echo ""
echo "Starting InboxIQ ML service on http://localhost:${PORT}"
echo "Interactive docs: http://localhost:${PORT}/docs"
echo ""

exec uvicorn app.main:app --reload --host 0.0.0.0 --port "$PORT"
