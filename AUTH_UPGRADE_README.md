# SmartAsset multi-user authentication upgrade

This is an **overlay** for the existing SmartAsset repository. It adds account registration, password login, Google Authenticator-compatible TOTP, one-time recovery codes, per-user asset ownership, and server-side authorization. It preserves the existing AI worker, storage, and AssetSphere marketing page.

## Important deployment gate: HTTPS first

The current AWS deployment uses an internet-facing ALB on HTTP port 80. Do **not** collect passwords or authenticator codes over that HTTP endpoint.

`Auth::start()` deliberately returns HTTP 426 unless the request arrived over HTTPS. Behind the ALB it recognizes `X-Forwarded-Proto: https`. Keep `AUTH_ALLOW_INSECURE_HTTP` unset/false in production.

Before enabling public registration:
1. Use a domain name you control and create a DNS record pointing to the ALB.
2. Request an AWS Certificate Manager public certificate in `us-east-1` for that domain and complete DNS validation.
3. Add inbound TCP 443 to the ALB security group.
4. Add an HTTPS:443 listener using that ACM certificate, forwarding to the existing `smartasset-app-tg` target group.
5. Change the HTTP:80 listener to redirect to HTTPS:443 (HTTP 301).
6. Verify the domain loads with a valid browser padlock and that requests reach PHP with `X-Forwarded-Proto: https`.

The existing `*.elb.amazonaws.com` DNS name cannot itself be used to request an ACM public certificate. If you do not have a domain, use an HTTPS front end such as CloudFront with the ALB as its origin and configure the origin and forwarding behavior carefully; do not enable insecure HTTP authentication as a shortcut.

## Files in this overlay

- `shared/Auth.php`: session, CSRF, password-independent auth helpers, TOTP (RFC 6238), AES-256-GCM secret encryption, recovery codes.
- `app-processor/public/signup.php`, `login.php`, `verify-2fa.php`, `setup-2fa.php`, `recovery-codes.php`, `logout.php`: account and 2FA flows.
- `migrations/004_multi_user_auth.sql`: users, recovery codes, login rate limits, asset ownership.
- Updated `index.php`, `upload.php`, `status.php`, `search.php`, and frontend JS: enforce account boundaries.
- Updated Dockerfile/bootstrap: include and apply the migration, then grant the restricted app DB role the required table privileges.
- `infrastructure/aws/configure-auth-secret.sh`: create/inject a stable TOTP-encryption key using Secrets Manager.
- `infrastructure/aws/run-auth-migration.sh`: run the migration through the existing private ECS bootstrap task.

## Apply to the repository

From the repository root on `manuforge1`, copy/extract this overlay into the root so the folders merge:

```bash
unzip -o /tmp/smartasset-auth-upgrade.zip -d .
git status
git diff --check
```

Review the diff. Do not overwrite `.env`, AWS credentials, task-definition secrets, or any existing secret files. The overlay does not contain a production `.env`.

Then commit and push:

```bash
git add shared/Auth.php app-processor infrastructure/aws/bootstrap.php \
  infrastructure/aws/configure-auth-secret.sh infrastructure/aws/run-auth-migration.sh \
  migrations/004_multi_user_auth.sql AUTH_UPGRADE_README.md
git commit -m "Add multi-user accounts and authenticator 2FA"
git push origin main
```

GitHub Actions should build and deploy the application and worker images. Confirm the app and worker ECS services are healthy before proceeding.

## Configure the encryption key and migrate the database

Run these commands once from the Linux host with AWS CLI access:

```bash
cd ~/smart-asset-platform
bash infrastructure/aws/configure-auth-secret.sh
```

This creates `smart-asset-platform/auth-encryption-key` in AWS Secrets Manager if it does not exist, adds it to the app task definition, grants the ECS task execution role permission to read it, and updates the app service. The script intentionally reuses an existing secret rather than rotating it.

**Do not delete or rotate this secret.** Existing encrypted TOTP secrets cannot be decrypted if this key is lost or changed.

After the new image is deployed and the secret is configured, run:

```bash
bash infrastructure/aws/run-auth-migration.sh
```

This clones the existing private bootstrap task definition, points it at the newly deployed app image, and runs the updated bootstrap script. The migration is idempotent. It creates the account tables and adds `assets.user_id`, then grants the application DB role the required permissions.

Check the task output and CloudWatch bootstrap log. Do not continue if the migration task fails.

## Test the user flow

After HTTPS is live and the migration succeeds:

1. Open `https://YOUR_DOMAIN/signup.php`.
2. Create a test account using a unique email and a strong password.
3. Scan the QR code with Google Authenticator (or another TOTP-compatible authenticator).
4. Enter the six-digit code to enable 2FA.
5. Save the one-time recovery codes somewhere safe.
6. Upload an image or PDF. Confirm it appears in that account's dashboard.
7. Sign out, create a second test account, and confirm its dashboard does not show the first account's assets.
8. Try a direct status lookup using the first account's asset UUID while signed in as the second account; it must return 404.
9. Confirm semantic search results are restricted to the signed-in user's assets.
10. Sign out and confirm the dashboard and JSON endpoints reject unauthenticated access.

## Data and feature notes

- Existing assets receive `user_id = NULL` during migration and are intentionally hidden from customer dashboards. They are not automatically assigned to the first registrant because their rightful owner is unknown. If you need to preserve demo assets, assign them deliberately to a designated account using a reviewed one-time SQL statement.
- Google Authenticator uses standard six-digit TOTP with a 30-second period and a small clock-skew tolerance.
- Authenticator secrets are encrypted at rest with AES-256-GCM using the stable Secrets Manager key. Recovery codes are stored as SHA-256 hashes and are single-use.
- Passwords are stored with PHP `password_hash()` and checked with `password_verify()`.
- Signup/login forms use CSRF tokens; login and 2FA attempts are rate-limited by email and client IP.
- The dashboard, upload, status, and semantic-search endpoints enforce authenticated ownership on the server.
- This initial implementation does not yet include email verification, email-based password reset, account deletion, organization/team sharing, or an account-management screen to rotate 2FA. Do not advertise those as implemented.
- The QR image is rendered in the browser using the qrcode.js CDN library. The actual TOTP secret remains in the page's enrollment session and is encrypted before database storage.
- This is an implementation package for review, not a claim that the code has been deployed or production-audited. Complete the HTTPS and two-account isolation tests before sharing the service publicly.
