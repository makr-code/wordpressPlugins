# ThemisDB Build Fulfillment

## Target pipeline

`confirmed order + active license -> build job -> GitHub Actions -> signed callback -> validated artifact -> protected license download`

The pipeline is implemented as a separate `themisdb-build-fulfillment` plugin. Order Request remains the owner of orders/licenses, GitHub Bridge remains the shared authenticated GitHub client, and the new plugin owns build fulfillment state and artifact storage.

## Data contract

Each license creates at most one build job with:

- opaque UUID correlation ID;
- Order, license and customer IDs;
- edition and non-secret entitlement limits;
- hashed short-lived build token;
- GitHub workflow/ref/run state;
- artifact URL, local path, size and SHA-256;
- explicit lifecycle and retry error.

The raw license key and customer PII are never workflow-dispatch inputs. A workflow receives an opaque correlation ID plus a short-lived manifest token and retrieves the minimum build entitlement over HTTPS.

## Lifecycle

1. **Eligible** — license changes from pending to active after confirmed/compliant order processing.
2. **Queued** — `themisdb_license_activated` creates one idempotent job.
3. **Dispatching** — WordPress calls the configured GitHub `workflow_dispatch` endpoint.
4. **Running** — correlation state records run ID/URL and retry count.
5. **Callback** — GitHub sends a timestamped HMAC-signed completion payload.
6. **Ingesting** — WordPress allowlists GitHub download hosts, fetches the archive, verifies SHA-256 and stores it in a non-public uploads directory.
7. **Ready** — only the owning active-license customer can stream the artifact.
8. **Failed/expired** — visible in admin and retryable without duplicating a delivery.

## Implementation batches

1. **Foundation — started**
   - Order fires one explicit `themisdb_license_activated` lifecycle hook.
   - Build Fulfillment owns its table and idempotent job creation.
2. **Dispatch and manifest — implemented**
   - Settings for GitHub repository/workflow/ref.
   - Authenticated one-time build manifest endpoint.
   - `workflow_dispatch` through GitHub Bridge client plus run correlation.
3. **Callback and artifact ingestion — implemented**
   - Timestamped HMAC signature.
   - GitHub host allowlist, redirect limit, size limit and SHA-256.
   - Protected storage and atomic ready transition.
4. **Customer delivery — implemented**
   - License Portal lists ready artifacts.
   - Ownership/session/capability check and streaming route.
   - Download audit/expiry.
5. **Operations**
   - Admin job table and retry/cancel.
   - GitHub workflow example.
   - Vanilla WordPress E2E and release package.

## Security invariants

- No customer PII, raw license key or repository token in public workflow inputs.
- Callback secret is read from `THEMISDB_BUILD_CALLBACK_SECRET`, not committed.
- Artifact URLs are not exposed as direct public upload URLs.
- A SHA-256 match is mandatory before a job becomes ready.
- One active job per license and one delivery record per completed build.
- Failed dispatch/callback/import states remain queryable and retryable.
