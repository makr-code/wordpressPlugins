# WordPress Plugin Data Contracts

This document records the runtime data routes owned by the ThemisDB plugin set. WordPress is the trust and persistence foundation; no Support, Order, briefing, or GitHub data is treated as one shared domain.

## Storage and transport baseline

| Layer | WordPress primitive | Contract |
|---|---|---|
| Content | Posts, terms, post meta, media | Public/product/content plugins read and render WordPress-owned content. |
| Accounts | `WP_User`, sessions, cookies | Support customer sessions and Order customer access remain separate plugin domains. |
| Configuration | Options and constants | Secrets stay outside exports and source control; feature flags remain options. |
| Public requests | REST, AJAX, `admin-post` | Every mutation validates nonce/capability, email/domain, or token at its boundary. |
| Scheduling | WP-Cron plus external system cron | Cron is a retry/delivery trigger, not an exactly-once guarantee. |
| Delivery | `wp_mail` | SMTP acceptance is not recipient delivery; operational smoke tests are required. |
| Cross-plugin | Explicit actions/filters | Source plugin, source type and source ID are part of every shared callback contract. |

## Domain ownership

| Domain | Owner | Persistent contract | Allowed consumers |
|---|---|---|---|
| Support tickets, customer sessions, incidents, support mail log | `themisdb-support-portal` | `themisdb_support_*`, `themisdb_customer_*`, `themisdb_incident_log`, `themisdb_mail_log` | Support Portal; GitHub Bridge through explicit ticket hooks |
| Orders, payments, licenses, contracts and Order support tickets | `themisdb-order-request` | Order-owned custom tables and options | Order Request; GitHub Bridge through `themisdb-order-request/support_ticket` |
| Newsletter/security consent and campaigns | `themisdb-email-briefings` | `themisdb_briefing_subscribers`, `campaigns`, `deliveries` | Email Briefings only; consumers subscribe by explicit consent, not by copying other domains |
| GitHub source links and sync cursors | `themisdb-github-bridge` | `themisdb_github_links` and Bridge options | Order and Support via source identity callbacks |
| Downloads, wiki, release and Docker metadata | Owning content plugin | Posts/options/transients/cache | Theme and public API rendering |
| Backups | `themisdb-db-backup` | Local ZIP, hash chain and metadata | Authorized administrators only |

Support and Order remain separate ticket systems even where legacy table names overlap. Email consent must not be inferred from a support request or order.

## Cross-plugin pipelines

### Support/Order to GitHub

1. The source plugin owns the ticket and emits a typed hook.
2. Bridge identifies the source with `(source_plugin, source_type, source_id)`.
3. Bridge sanitizes/minimizes the outbound payload and creates or links an Issue/PR.
4. Bridge stores cursor, commit, patch and remote identifiers in its own table.
5. Imported comments, reviews and patches return as internal messages in the originating ticket system.
6. Uniques on external references prevent duplicate message imports; a process lock protects remote creation.

Private ticket bodies, customer e-mail, license keys and IP data are not valid GitHub payload fields.

### Email briefing lifecycle

1. Public `admin-post` submission validates nonce, explicit consent, categories and honeypot and applies an IP-hash rate limit.
2. Pending subscriber data records consent text/time and token hashes.
3. `wp_mail` sends a single-use confirmation link.
4. Confirmed records alone qualify for campaign delivery.
5. Hourly cron/manual dispatch atomically claims a unique `(campaign_id, subscriber_id)` delivery row.
6. Delivery status is `sent` or `failed`; a campaign with failures ends as `sent_with_failures`.
7. Every campaign includes an HMAC-signed unsubscribe URL. Confirmed resubmission by a third party is a generic no-op.

### Backup

1. The backup plugin reads the WordPress database through the configured DB credentials.
2. Dumps are packaged as ZIP files with hash-chain metadata and restore-safe SQL session settings.
3. Backups are local files and therefore contain PII, configuration-derived values and potentially secrets.
4. Restore remains an operational drill, not a schema inference from the ZIP metadata.

## External routes

| Route | Purpose | Required controls |
|---|---|---|
| GitHub API | Issues, PRs, comments, reviews and patches | Fine-grained token, repository allowlist, TLS, payload minimization, rate/retry handling |
| WordPress `wp_mail` / SMTP | Support, Order and Email Briefings | SMTP outside source control, bounce/failure visibility, recipient consent and delivery smoke test |
| Docker Hub | Container metadata/downloads | Public read where possible; token only in WordPress configuration |
| EPServer/payment/WooCommerce routes | Order/license/provider integration | Provider allowlist, credential references, signature/idempotency validation |
| Local filesystem | Backups, benchmark catalogs and uploads | Web-server access rules, permissions, retention and encryption policy |
| Browser storage | Theme/graph UI preferences only | Never place access tokens, PII or license secrets in `localStorage` |

## Explicit non-contracts

- A ticket ID from Support Portal is not an Order ticket ID.
- A WordPress user e-mail is not evidence of briefing consent.
- A GitHub Issue link is not ownership transfer.
- A scheduled WordPress event is not a duplicate-send guarantee.
- Public REST registration is not the permission model; each callback must expose only intended fields.
- `wp_mail()` returning true is not proof of inbox delivery.

## Lifecycle requirements

- Uninstall must remove only the uninstalling plugin's custom tables, options and cron hooks.
- Schema versions must validate required columns/indexes after upgrade.
- Failed external sends keep auditable status and are not silently retried without idempotency protection.
- External tokens and credentials must remain in the target environment, never in backup exports or documentation.
- Public data routes such as taxonomies and demo network maps must remain field-limited and bounded.
