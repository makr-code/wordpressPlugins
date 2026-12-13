# ThemisDB Email Briefings

Integrated WordPress newsletter and security-advisory subscriptions with double opt-in.

## Usage

Place `[themisdb_email_briefings]` on a public page. Subscribers select product news, security advisories, or both. Confirmation and unsubscribe links are token-based and do not expose email addresses.

Campaigns are created under **E-Mail Briefings**. Drafts are explicitly queued, dispatched in batches, deduplicated per subscriber, and recorded with delivery status. This plugin uses the WordPress mail transport; production SMTP configuration and a delivery smoke test remain deployment requirements.

## Privacy and operations

- Consent timestamp, exact consent text, selected category, and source are retained.
- IP addresses are stored only as HMAC hashes for abuse-rate limiting.
- Confirmation tokens are single-use and cleared after confirmation.
- Unsubscribe links are included in every queued campaign.
- Subscriber deletion removes the consent row and delivery history.
- No subscriber data is shared with Support or Order plugin tables.
