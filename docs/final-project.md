# Multimodal Smart Asset Management Platform

**Student:** Serge Ehinnou  
**Course:** CIS3100 (course identifier printed in the supplied project guide; confirm the course listing before submission)  
**Repository:** https://github.com/Serge-EH77/smart-asset-platform  
**Deployment provider:** AWS (instructor-approved alternative to Google Cloud)

## Overview

SmartAsset is a PHP web application that ingests images, PDF documents and audio files, processes them asynchronously, stores structured metadata and AI-generated content descriptions in PostgreSQL, and retrieves conceptually related assets using vector similarity. The project has a local Docker Compose mode and a cloud deployment using AWS-managed infrastructure.

The upload endpoint registers the asset, stores its contents and responds with HTTP 202 and PENDING rather than waiting for AI analysis. A separate worker receives jobs, performs content extraction and AI inference, and updates the dashboard's asset state. In the cloud, the upload event travels through S3 and SQS, decoupling the web service from the worker.

## Architecture

```mermaid
flowchart LR
  Browser[Browser] --> ALB[IP-restricted Application Load Balancer]
  ALB --> App[PHP app processor - ECS Fargate]
  App -->|Register asset| DB[(Private Amazon RDS PostgreSQL + pgvector)]
  App -->|Upload bytes| S3[(Private Amazon S3)]
  S3 -->|ObjectCreated event| Q[Amazon SQS]
  Q -->|Long polling| Worker[PHP AI worker - ECS Fargate]
  Worker -->|Read asset| S3
  Worker -->|Nova analysis and Titan embeddings| AI[Amazon Bedrock]
  Worker -->|Speech to text inside worker| T[Whisper.cpp tiny model]
  Worker -->|Metadata, summaries, transcript, vectors and job state| DB
  App -->|Query vectors| AI
  App -->|Rank assets by cosine distance| DB
  GH[GitHub Actions] -->|OIDC temporary role| Deploy[AWS deployment permissions]
  GH -->|Build and push| ECR[(Amazon ECR)]
  ECR --> App
  ECR --> Worker
  Deploy -->|New task definitions| App
  Deploy -->|New task definitions| Worker
```

Local mode: Docker Compose runs app-processor, ai-worker and pgvector/PostgreSQL on a private Docker network. Local shared file storage and a polling worker simulate the event flow; the mock AI mode avoids invoking paid models. The cloud smoke configuration provided a bridge to actual AWS services before deployment.

## Cloud services and approved substitutions

| Original guide | AWS implementation | Purpose |
|---|---|---|
| Google Cloud Run | Amazon ECS on Fargate | Managed container execution |
| Google Artifact Registry | Amazon ECR | Versioned container images |
| Cloud Storage | Amazon S3 | Private asset storage and object-created events |
| Pub/Sub | Amazon SQS | Asynchronous job queue with visibility timeouts/redelivery |
| Cloud SQL | Amazon RDS PostgreSQL 16 | Private relational database and pgvector |
| Vertex AI/Gemini | Amazon Bedrock: Nova Lite | Image/PDF/transcript analysis |
| Vertex AI embedding models | Amazon Titan text and multimodal embeddings | Semantic and cross-modal retrieval |
| Cloud speech processing | Whisper.cpp inside ECS worker | Audio transcription; no separate service subscription |
| IAM service accounts | ECS task roles and execution roles | Workload identities and scoped access |
| Cloud Build or GitHub Actions | GitHub Actions with OIDC | Automated build, verification and delivery |
| Cloud Logging | Amazon CloudWatch Logs | Service and worker diagnostics |

Fargate is the assigned managed-container alternative; this version uses one desired application and one desired worker task, with manual scaling to zero for pauses. Automatic queue-driven scaling to zero is not configured.

## Data flow and reliability

1. The web application validates MIME type, actual file contents, size and filename. S3 mode commits the asset row before writing the object, so the queue-triggered worker can find the record.
2. The upload handler returns HTTP 202 and a UUID. No summarization or embedding inference runs in the upload request.
3. An S3 object-created notification reaches SQS. The long-running worker claims the asset using an atomic update, and obtains a unique claim token. The local polling mode uses SELECT ... FOR UPDATE SKIP LOCKED.
4. The worker downloads the asset, computes SHA-256, extracts MIME/size and, for images, dimensions. Bedrock Nova Lite produces a structured summary and tags; Whisper.cpp produces audio text locally in the worker; Bedrock summarizes and embeds the transcript.
5. Titan models create embeddings. SQL stores JSONB metadata, summary, optional transcription, the two vectors, processing timestamps and job status.
6. The worker checks ownership via claim tokens and heartbeats. Queue visibility extensions and retry tracking address redelivery, transient model failures and stale claims. Invalid inputs fail without repeated processing; retryable errors return to PENDING up to the configured maximum.
7. The dashboard queries persisted state and displays the resulting asset information. Search embeds the submitted query synchronously and ranks completed assets by vector cosine distance.

Job states: PENDING -> PROCESSING -> COMPLETED; retryable failures return to PENDING; terminal failures become FAILED. SQS delivery is at-least-once, not exactly-once. The database claim token prevents a stale worker from committing a result after ownership changes.

## Vector search

- Text model: `amazon.titan-embed-text-v2:0` (1024 dimensions).
- Shared multimodal model: `amazon.titan-embed-image-v1` (1024 dimensions).
- Generation: `amazon.nova-lite-v1:0`.
- Both embedding columns are VECTOR(1024). This intentionally differs from the original guide's Google-specific 768/1408 dimensions.
- Separate HNSW indexes use vector_cosine_ops. The ORDER BY expression uses pgvector's cosine-distance operator, with results presented as 1 minus distance. The SQL restricts results to COMPLETED assets with the matching model identity.
- Text search uses the text-only model, with content summaries/tags and an audio transcript where applicable.
- Text-to-multimodal and image-to-multimodal queries use the same Titan multimodal embedding space. Uploaded photos use image pixels; PDFs and audio are represented by generated summaries and tags, so cross-modal search can retrieve a document from a related image. The raw PDF byte stream is not itself a multimodal embedding.
- Cosine similarity is a ranking score, not a probability or confidence percentage. Quality must be judged from the returned results.

## Containerization, CI/CD and security

Both PHP services use multi-stage Dockerfiles, dependency installation via Composer, runtime images and non-root www-data users. PHP includes the PostgreSQL driver and image processing support. Docker Compose provides service networking, health checks and persistence on the homelab.

ECR holds immutable image tags. The GitHub Actions workflow for main builds the images, checks PHP and dependencies, exchanges a GitHub OIDC token for temporary AWS credentials, pushes images to ECR, copies live ECS task definitions with new image references and waits for both expected revisions to complete. The workflow attempts to restore prior revisions if the requested rollout fails. The corrected verification polls explicit rollout states instead of immediately failing while the worker is still in progress. CI also runs Whisper against synthetic speech before deploying the worker.

The task roles have distinct app/worker permissions. An execution role retrieves the necessary database secret; a distinct one-off bootstrap role can access the RDS master secret for schema initialization. Application traffic uses a restricted database login, not the master login. RDS is not publicly accessible and PostgreSQL connections are configured for TLS certificate and hostname verification. S3 public access is blocked; AWS keys, passwords and .env do not belong in Git. GitHub's deployment role trusts only the repository's main-branch OIDC subject.

The current demonstration dashboard is not an authenticated public web service. Its ALB is restricted to the approved public IP address, and the browser demo uses HTTP, not HTTPS. Only synthetic/non-sensitive files are used. For broader production use, add user authentication, HTTPS (ACM), authorization, rate limits, automated scaling and a retention/deletion policy.

## Rubric and evidence

The original five categories add up to 100 points. This table maps the implementation to the rubric, **not a claim of a perfect score**. See [final acceptance and deployment evidence](final-validation.md) for the completed live verification.

| Category | Points | Implementation / evidence to capture |
|---|---:|---|
| Containerization & Building | 25 | Multi-stage app and worker Dockerfiles; USER www-data; successful local Compose health and prior local smoke-test output |
| Cloud Architecture & Eventing | 25 | HTTP 202 response; independent S3 -> SQS -> ECS worker path; ECS Fargate app and worker; AWS-approved equivalence; successful async state transitions |
| AI Integration | 20 | AWS SDK, Bedrock generation, Titan embeddings, Whisper transcription, JSONB results, status transitions, private RDS PostgreSQL |
| DevOps, CI/CD & Security | 15 | Dedicated task IAM roles, Secrets Manager, non-public storage/database, OIDC deployment, green Actions main-branch deployment |
| Functional App Experience | 15 | Valid media samples completed, rejected unsupported input, retry/error paths, asset state dashboard |
| Advanced vector search | Additional capability in guide | 1024/1024 model-compatible columns, HNSW indexes, text and cross-modal searches; image-query result includes related PDF |

## Development and debugging lessons

The initial Mac build hit a read-only Docker storage error, followed by an ARM64 pgvector image execution error. A standard PostgreSQL container ran correctly on the Mac, but the pgvector image still failed. Moving the repository to an x86_64 Ubuntu homelab allowed both PostgreSQL and pgvector to start successfully. PHP's strict_types declaration also needed to be the first statement without leading output.

The architecture progressed from local mock processing to real AWS AI smoke testing, then managed RDS and ECS Fargate. GitHub OIDC was configured with an exact repository subject. During CI/CD testing the first deployment uploaded the images successfully but treated an in-progress worker rollout as failure; the prior task revisions were restored. The verification logic was adjusted to poll the expected task revisions until rollout completion.

During the cloud acceptance test, Amazon Transcribe returned SubscriptionRequiredException because the AWS account was on the Free Plan. The worker exhausted its retry budget and marked that audio asset FAILED, while images and PDFs completed successfully. The audio path was changed to use Whisper.cpp in the ECS worker, retaining Bedrock summaries and embeddings. This avoids upgrading the AWS plan. The final cloud smoke test passed all 14 checks, including audio processing and cross-modal search. Record a successful GitHub Actions run separately.

## Known limitations

- Demonstration only; no account login or tenant-level isolation. Restricted HTTP access is not an internet-ready production deployment.
- Image uploads are bounded by size and pixel count; PDFs are limited to 4 MiB for real AI processing; the CPU speech-recognition path limits audio to 120 seconds and transcripts depend on audio quality.
- Model output can contain inaccurate summaries, tags, transcriptions or imperfect search results. Human inspection is required.
- The event pipeline is at-least-once. Claim tokens protect final writes, but repeated inference can still incur duplicate charges.
- A crash between database registration and object upload can leave an orphan PENDING row. A reconciliation/outbox mechanism would be a future improvement.
- Retry logic exists; intentional throttling under load and large-scale performance were not established by the current acceptance test.
- This version does not automate schema changes in CI. Future migrations must be deployed with an explicit migration plan.
- Fargate, ALB, RDS, public IPv4 and AI calls may incur AWS charges. Scaling tasks down does not stop all resource billing.

## Final evidence and remaining demo artifacts

- [x] Source commit at evidence collection: `20d25f706b051436277a0d9937e395e5c9301c09`
- [ ] Successful GitHub Actions run URL:
- [x] ECS service revisions: app 5, worker 5; both running 1/1 and COMPLETED.
- [ ] Dashboard screenshots with completed image, PDF and audio:
- [x] Invalid input rejected: HTTP 415 and HTTP 400.
- [ ] Text semantic search screenshot:
- [ ] Image-to-PDF search screenshot:
- [ ] Audio transcript and summary reviewed:
- [ ] Evidence JSON and cloud resource evidence reviewed for privacy:
- [ ] Repository access granted to the instructor if required (without adding credentials):

## References

- Course handout: CIS3100 Final Project: Multimodal "Smart Asset" Management Platform, supplied by the instructor.
- AWS ECS: https://docs.aws.amazon.com/AmazonECS/latest/developerguide/what-is-ecs.html
- Bedrock models: https://docs.aws.amazon.com/bedrock/latest/userguide/models-supported.html
- Titan text embeddings: https://docs.aws.amazon.com/bedrock/latest/userguide/model-parameters-titan-embed-text.html
- Titan multimodal embeddings: https://docs.aws.amazon.com/bedrock/latest/userguide/model-parameters-titan-embed-mm.html
- S3 event notifications: https://docs.aws.amazon.com/AmazonS3/latest/userguide/EventNotifications.html
- SQS visibility timeout: https://docs.aws.amazon.com/AWSSimpleQueueService/latest/SQSDeveloperGuide/sqs-visibility-timeout.html
- Whisper.cpp: https://github.com/ggml-org/whisper.cpp
- Converted Whisper models: https://huggingface.co/ggerganov/whisper.cpp
- Amazon Transcribe (optional paid-account implementation): https://docs.aws.amazon.com/transcribe/latest/dg/what-is.html
- pgvector: https://github.com/pgvector/pgvector
- GitHub OIDC with AWS: https://docs.github.com/en/actions/how-tos/secure-your-work/security-harden-deployments/oidc-in-aws

AI development assistance: ChatGPT was used to break down the project, generate and review implementation code, prepare deployment automation, diagnose errors and draft testing/documentation. The student executed the commands, configured AWS/GitHub and verified the project on the homelab. Review this section to ensure it reflects the actual work completed.
