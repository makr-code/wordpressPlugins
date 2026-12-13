# ThemisDB DB Backup and One-Way Transfer

## Supported transfer model

The plugin supports a reviewed one-way database push:

`local/source WordPress -> verified remote receiver -> manual target approval -> apply with rollback`

It does not bidirectionally merge WordPress sites and does not overwrite target-side secrets.

## Plesk setup

On both WordPress installations:

1. Install and activate `themisdb-db-backup`.
2. Keep HTTPS enabled.
3. Add the same random transfer secret:
   - source: **Remote-Secret**
   - target: **Receiver-Secret**
4. Target: enable **Receiver aktiv**.
5. Target: allow the exact source `site_url()`, for example `https://staging.example/wordpress`.
6. Source: set the target REST base URL, for example:
   `https://production.example/wp-json/themisdb-backup/v1`

Use the **Verbindung testen** button on the source. It verifies HTTPS, shared secret,
the exact source allowlist, receiver activation, replay protection and the remote
WordPress/PHP/plugin versions without creating or uploading a snapshot.

For production, the receiver must use storage outside the WordPress document root:

```php
define(
    'THEMISDB_DB_BACKUP_TRANSFER_DIR',
    '/var/www/vhosts/example/private/themisdb-transfers'
);
```

Plesk must grant the PHP/WordPress system user write access to this directory. The directory must not be mapped below `httpdocs`.

Configure a real Plesk system cron as the site's filesystem user:

```bash
*/5 * * * * /usr/local/bin/wp cron event run --due-now --path=/var/www/vhosts/example/httpdocs >/dev/null 2>&1
```

The path to `wp` varies by Plesk installation. WordPress visitor traffic must
not be the only mechanism for completing long transfer batches.
Set `DISABLE_WP_CRON` to `true` in `wp-config.php`. Transfer preparation is
intentionally refused when started by an FPM/HTTP request so a database dump
cannot be killed halfway by the Plesk process manager.

## Push

In the source WordPress admin:

1. Open **ThemisDB Backup**.
2. Run **Verbindung testen**.
3. Select **Transfer-sicheren Snapshot erstellen und übertragen**.
4. WP-Cron creates a sanitized database snapshot, uploads it in SHA-256 checked chunks and asks the receiver to verify the complete ZIP. Progress is persisted after every bounded batch.

In the target WordPress admin:

1. Open **ThemisDB Backup**.
2. Review the received Source URL, size and status.
3. Select **Freigeben**.
4. Select **Mit Rollback anwenden**.

Before applying, the target creates a normal database backup. If SQL import or URL replacement fails, it attempts an automatic restore from this rollback.
The rollback and all temporary dump files use the external transfer storage path.
During apply, the plugin installs a temporary MU-Plugin recovery bootstrap. If
PHP/FPM terminates after tables have already changed, the next WordPress request
can restore the rollback even when `active_plugins` has been affected.

## Data policy

The transfer snapshot excludes target-bound WordPress options including:

- `siteurl`, `home`, active theme/plugins and cron state;
- transfer, SMTP and GitHub secrets/tokens;
- build, payment and EPServer credentials;
- target upload paths and WordPress role state.

The user/license graph is transferred coherently from the source. User metadata
that references licenses, orders and contracts is not mixed with target-side
values after import.

The receiver rewrites the source `home_url` and `site_url` values for target content after import. Files, `wp-content/plugins`, themes and `wp-config.php` are deliberately not part of the database transfer. Deploy code through release ZIPs or WP-CLI and copy uploads separately when required.

## Operational notes

- Use PHP 7.4+ and WordPress 5.8+.
- Use a system cron for both source backup work and target operation.
- Put the target in a maintenance window for the final apply step.
- Run `scripts/production-preflight.php` on the target after configuration.
- Test the complete push against a Plesk staging copy before production.
- A successful transfer verification is not production approval; Apply remains an explicit administrator action.
