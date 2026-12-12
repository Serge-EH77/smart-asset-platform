#!/usr/bin/env bash
set -euo pipefail
# Recreate only the two application containers, removing temporary credentials.
# Keep the database and both volumes.
docker compose up -d --force-recreate app-processor ai-worker
echo "Restored normal Compose configuration. Verify AI_MODE=mock and STORAGE_DRIVER=local in .env."
