# Batch 3.4: real AWS AI smoke test

The installer preserves local mock mode and does not provision paid AWS compute.

1. Run `bash infrastructure/aws/setup-ai-permissions.sh`.
2. Run `bash infrastructure/aws/cloud-smoke.sh` to verify model dimensions, apply migration 003, build/lint, and launch the AWS-backed app against the **local** PostgreSQL database. It uses a one-hour STS session with permissions restricted to our own project resources. The dashboard remains bound to loopback. Production ECS uses task roles, not these credentials.
3. Through the existing SSH tunnel, upload a small JPG or PNG, a PDF under 4 MiB, and a short MP3/WAV speech recording. The worker should receive S3 events from SQS and move assets to COMPLETED. Audio transcription can take several minutes.
4. Check `docker compose logs --tail=100 ai-worker`. In the SQL query below, verify Bedrock mode and 1024 dimensions for both vectors.
5. Search by text, text-to-multimodal, and upload a query image. For cross-modal retrieval, try an image matching a PDF's subject; it should search photos AND content-summary embeddings from PDFs/audio.
6. Stop the temporary AWS integration when finished using `bash infrastructure/aws/restore-local.sh`. Original mock records remain visible but are excluded from semantic search.
7. Do not commit .env, credentials or generated output. Commit only source changes.

```bash
docker compose exec -T postgres-db sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < tests/verify-ai.sql
```

Limitations: this is not a production multi-tenant system. The demo has no login or rate limiter and must remain inaccessible to the general internet. PDFs are capped at 4 MiB and images at 24 megapixels, then converted to model-sized JPEGs. Audio needs S3 and AWS Transcribe. Document and audio embeddings represent generated summaries rather than the original byte stream. Model responses may be incorrect. SQS offers at-least-once delivery; tokens prevent stale database writes but retries can pay for duplicate inference. A failed S3 upload may leave a failed database record, and a crash between DB insert and S3 upload may leave an orphan PENDING record. No public deployment, RDS initialization, CI/CD, or live AWS calls were run by the installer on its own.

AWS API references:
- https://docs.aws.amazon.com/bedrock/latest/userguide/model-parameters-titan-embed-text.html
- https://docs.aws.amazon.com/bedrock/latest/userguide/model-parameters-titan-embed-mm.html
- https://docs.aws.amazon.com/bedrock/latest/APIReference/API_runtime_Message.html
- https://docs.aws.amazon.com/nova/latest/userguide/modalities-document.html
- https://docs.aws.amazon.com/transcribe/latest/APIReference/API_StartTranscriptionJob.html
- https://docs.aws.amazon.com/STS/latest/APIReference/API_GetFederationToken.html
