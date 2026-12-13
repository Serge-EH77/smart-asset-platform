# Final cloud validation

**Result: 14/14 automated acceptance checks passed.**

- Test completion: 2026-12-12T19:20:50.604785+00:00
- Source commit at evidence collection: `20d25f706b051436277a0d9937e395e5c9301c09`
- Working tree at evidence collection: clean
- Evidence is a snapshot supplied by the final smoke test and cloud evidence collector.
- No credentials, AWS account IDs, endpoint addresses, raw asset UUIDs or unrelated asset filenames are included.

## Acceptance tests

| Check | Result | Verified condition |
|---|---|---|
| ALB health | PASS | HTTP 200, database-backed health endpoint |
| Unsupported file rejected | PASS | HTTP 415 |
| Empty query rejected | PASS | HTTP 400 |
| Upload solar-rooftop.png | PASS | HTTP 202, PENDING |
| Upload solar-energy-notes.pdf | PASS | HTTP 202, PENDING |
| Upload server-cooling-notes.pdf | PASS | HTTP 202, PENDING |
| Upload solar-voice.wav | PASS | HTTP 202, PENDING |
| Processing solar-rooftop.png | PASS | COMPLETED |
| Processing solar-energy-notes.pdf | PASS | COMPLETED |
| Processing server-cooling-notes.pdf | PASS | COMPLETED |
| Processing solar-voice.wav | PASS | COMPLETED |
| Search text | PASS | Related solar assets returned with descending similarity |
| Search cross | PASS | Related assets retrieved in the multimodal space |
| Search image | PASS | Related solar PDF retrieved from an image query |

## ECS service deployment snapshot

| Service | State | Desired | Running | Pending | Revision | Rollout |
|---|---|---:|---:|---:|---:|---|
| smart-asset-app | ACTIVE | 1 | 1 | 0 | 5 | COMPLETED |
| smart-asset-worker | ACTIVE | 1 | 1 | 0 | 5 | COMPLETED |

## Semantic and cross-modal retrieval

| Mode | Related solar asset ranks | Solar PDF rank | Unrelated control PDF rank |
|---|---|---|---|
| text | 1, 2, 3 | 1 | 4 |
| cross | 1, 2, 3 | 1 | 4 |
| image | 1, 2, 3 | 3 | 4 |

Ranks are one-based. A passing search is a functional retrieval check, not a statistical relevance evaluation.

## Selected infrastructure evidence

- RDS PostgreSQL version: 16.16; publicly accessible: false.
- RDS database status: available.
- S3 BlockPublicAcls: true.
- S3 IgnorePublicAcls: true.
- S3 BlockPublicPolicy: true.
- S3 RestrictPublicBuckets: true.

## Audio troubleshooting and CI/CD

The original Amazon Transcribe call hit SubscriptionRequiredException with the AWS Free Plan. The worker subsequently used Whisper.cpp for speech recognition and continued using Bedrock for analysis and embeddings. The final acceptance test verifies successful audio processing; the transcript should also be reviewed manually.

The ECS revision and acceptance results are verified by the collected evidence. A successful GitHub Actions run URL should be attached separately after checking the Actions page.

## Scope

This record demonstrates the final automated functional checks and deployment state. It does not establish a course grade, independent model accuracy, load-testing results, or public production security.
