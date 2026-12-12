# Final demonstration checklist

## 1. Confirm the final GitHub Actions run

Open https://github.com/Serge-EH77/smart-asset-platform/actions and verify the most recent main-branch SmartAsset CI/CD run is green. Capture the successful run and commit shown. Do not claim a green run until it actually succeeds.

Run on the homelab:

    export AWS_REGION=us-east-1 AWS_DEFAULT_REGION=us-east-1 AWS_PAGER=""
    ALB=$(aws elbv2 describe-load-balancers --names smartasset-alb --query 'LoadBalancers[0].DNSName' --output text)
    curl -fsS "http://$ALB/health.php"
    bash tests/collect-cloud-evidence.sh

Both ECS services should be ACTIVE, desired/running 1/1, pending 0, and rollout COMPLETED. RDS must be private; S3 public access block should be enabled; ALB target should be healthy.

## 2. Run the synthetic acceptance test

    python3 tests/cloud-final-smoke.py --base-url "http://$ALB"

The Free Plan version transcribes audio using the bundled Whisper model on ECS; Bedrock generates the resulting summary and embeddings. Audio is limited to 120 seconds. It uploads four original test assets: a solar-themed PNG, solar PDF, unrelated server-cooling PDF, and short synthetic spoken WAV. It checks rejection of a plain text upload and empty search, polls the processing states, then tests text, text-to-multimodal and image-to-multimodal retrieval. The query image is separate from the uploaded image. The image-to-PDF test checks that the related solar PDF is returned.

The test invokes real AI and may incur small AWS charges. It creates four permanent demo assets in the cloud database/bucket; it never deletes or purges existing data. Repeating with the same /tmp/smartasset-final-results.json checkpoint resumes the same uploaded IDs. If an upload response is lost after acceptance, inspect the dashboard before re-uploading. If an older status API shape cannot be recognized, check all four assets in the dashboard and resume with:

    python3 tests/cloud-final-smoke.py --base-url "http://$ALB" --skip-status

This does not independently verify the four job states; do not use it before the manual check. If a sample fails or remains PENDING, inspect worker logs and rerun with the same checkpoint after correcting the issue.

    aws logs tail /ecs/smart-asset-platform/worker --since 30m

## 3. Browser demonstration

From the Mac, substitute the ALB DNS printed on the homelab:

    ssh -N -L 8082:YOUR-ALB-DNS:80 manultk@manuforge1

Open http://localhost:8082. The ALB accepts traffic only from the homelab's allowed public IP.

Capture:
- dashboard showing image, PDF and audio marked COMPLETED;
- an image/metadata detail with tags and summary;
- the audio transcription and summary;
- text query "renewable photovoltaic rooftop solar energy";
- cross-modal text query "rooftop solar panels";
- image query using solar-query.png showing solar-energy-notes.pdf among ranked results;
- optional invalid input response.

Compare the related solar results against the unrelated cooling document. Scores are rankings, not probabilities; a related item should rank sensibly but the exact position varies.

## 4. Evidence and submission

- Complete the checkboxes in docs/final-project.md using actual results.
- The evidence script collects only selected AWS resource fields, but reports can contain account IDs, asset names, task revisions and URLs. Review and redact private metadata before sharing.
- Save screenshots and a successful GitHub Actions link. Do not include IAM keys, secret values, .env, credentials, or private/real media.
- Verify git status is clean and the latest source is pushed. The final test/report files may be committed; generated runtime evidence in /tmp need not be committed.
- If the repository is private, give the instructor access through GitHub's normal repository-sharing process.
- Confirm the instructor's requested submission format. The supplied handout states the rubric but does not prescribe a particular zip, video length, or written report format.

## 5. Short presentation outline (about 3 minutes)

1. Problem and architecture: users upload media; async processing avoids blocking on AI.
2. Show local Compose and explain the AWS equivalents (S3, SQS, ECS, RDS and Bedrock).
3. Demonstrate one completed image/PDF/audio and show a real transcript.
4. Demonstrate semantic search and image-to-document retrieval in the shared embedding space.
5. Show the successful Actions workflow and ECS running revisions; explain IAM roles, secrets and the exact main-branch OIDC trust.
6. Explain one debugging lesson (moving from ARM64 Mac to x86_64 Ubuntu, or correcting ECS rollout verification) and one limitation/future improvement.

Do not call AWS credentials or account data part of the demonstration. Use the provided synthetic fixtures. Do not stop/delete the cloud deployment until grading/demo access is no longer needed. To pause only Fargate task billing after grading, use infrastructure/aws/pause.sh; ALB and RDS continue to incur charges.
