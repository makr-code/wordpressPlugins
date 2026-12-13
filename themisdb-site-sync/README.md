# ThemisDB Site Sync

Delta-first WordPress content synchronization through signed GitHub Releases.

## Modes

- **Source** watches allowed post types, terms, menus and allowlisted options, creates the next signed delta package, uploads it as `site-delta/vN`, and records the published revision.
- **Receiver** polls the configured repository, downloads the next sequential release, verifies signature/hash/assets, and waits for an explicit administrator approval before applying it.

## Package

Each release contains:

- `manifest.json`
- `operations.json`
- `assets/<sha256>` for changed upload files

The manifest carries a stable site UUID, base revision, target revision, source URLs, operation hash, asset hashes and an HMAC signature. Only WordPress-semantic operations are accepted.

## Policy

Post types, taxonomy names, post-meta keys and option names are explicitly allowlisted. Unknown plugin taxonomies remain local until they are added to both Source and Receiver policies. Users, credentials, active plugins, active theme and server configuration are not imported. Plugin and theme code must continue to use their dedicated signed release ZIPs.

## Storage

For production, define an external directory in `wp-config.php`:

```php
define(
    'THEMISDB_SITE_SYNC_STORAGE_DIR',
    '/var/www/vhosts/example/private/themisdb-site-sync'
);
```

The path must be outside the webroot and writable by the WordPress system user.

## Setup

1. Activate the plugin and choose one mode per installation.
2. Configure one repository and separate least-privilege GitHub tokens.
3. Set the same random signature secret on Source and Receiver.
4. Use the GitHub connection test.
5. Source: publish a bootstrap delta.
6. Receiver: fetch, review and apply the release.
7. Later exports contain only changed entities and missing media blobs.

Use **GitHub-Token loeschen** in the settings to explicitly remove a previously
saved broad token. An empty token field alone intentionally preserves the
current value.

In Source mode, **GitHub Delta-Release** is also available as:

- a side metabox in the editor for each allowed post type;
- a row action in the post/page list.

The article action publishes only the selected entity and its referenced media/relations. Other pending changes remain queued for the next global or article release.

## VS Code / CLI publisher

After the WordPress Source is configured, a delta can be published directly from VS Code:

```bash
php themisdb-site-sync/tools/publish-delta.php C:/xampp/htdocs/wordpress/wp-load.php
php themisdb-site-sync/tools/publish-delta.php C:/xampp/htdocs/wordpress/wp-load.php 123
php themisdb-site-sync/tools/publish-delta.php C:/xampp/htdocs/wordpress/wp-load.php my-article-slug
```

The first command publishes all pending Source changes. The latter commands publish only one article/page and its dependencies. This is the direct handoff from the WordPress Site Factory: run the Factory/importer first, then run the CLI publisher in the same VS Code task.

## WordPress Site Factory compatibility

The default policy includes the Site Factory's Pages/Posts, `category`, `post_tag`, ThemisDB taxonomies, safe Factory `themisdb_*` document metadata and `show_on_front`/front-page references. Inline media are resolved from both WordPress numeric references and `/wp-content/uploads/...` URLs, covering Factory-imported images, audio, video and documents.

Co-Authors Plus is integrated when the same plugin model is installed on Source and Receiver. `guest-author` posts, `cap-*` author metadata, `author` terms, post relationships and avatar attachments are part of the default allowlist. Guest-author records are still treated as content entities; no WordPress user accounts or passwords are imported.

## Scope

The initial release is a bootstrap delta for all allowed post types and relationships. Later releases must apply sequentially from their declared `base_revision`. Full packages are reserved for bootstrap, missing baselines and recovery.

## Tests

```bash
php themisdb-site-sync/tests/site-sync-test.php /path/to/wp-load.php
```
