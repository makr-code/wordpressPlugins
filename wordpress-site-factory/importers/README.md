# Importers

This folder contains the importer layer for the WordPress site factory.

## Purpose

The importer layer reads the externally linked source directories under the repo-local
`source-links/` folder and prepares them for WordPress import.

## Current scripts

- `source_manifest.py` — scans all configured source roots and produces a manifest
  that can be used to decide which content should be imported and how.
- `docs_manifest.py` — generates a normalized documentation manifest for `source-links/docs`
  and includes SHA-256 hashes per document so the import pipeline can decide what is new,
  updated, or unchanged.
- `docs_sync.py` — compares a current docs manifest with the previous cached state and emits a
  CRUD-style change plan (new / updated / deleted / unchanged).
- The manifest groups files by source root and adds filename, type, and tag hints to
  make later WordPress import tasks easier.

## Usage

```bash
python source_manifest.py --json
```

```bash
python source_manifest.py --write
```

```bash
python docs_manifest.py --write
python docs_sync.py --manifest wordpress-site-factory/output/docs_cache.json
```

These outputs are stored under `wordpress-site-factory/output/` and can be used by later
importers or validation scripts.

## Bootstrap and site assembly

The site factory does more than scan source files. The main build entry point also boots the WordPress instance by:

- validating the site connection and active theme/plugin state
- ensuring the AI guest-author roster is present for ThemisDB co-author metadata
- uploading AI author avatars into the WordPress media library and attaching them to the guest-author profiles
- applying taxonomy and page scaffolding before the docs import pipeline runs

This keeps the WordPress instance aligned with the repository-backed source and ensures imported documents can be assigned to the expected co-author identities.

## Planned additions

- docs importer -> WP posts
- benchmarks importer (implemented as catalog pipeline)
- release importer
- examples importer
- validation pipeline

## Benchmark import pipeline

The benchmark data pipeline normalizes heterogeneous benchmark JSON files from
`source-links/benchmarks/benchmark_results` into a stable catalog file:

- source parser: `benchmark_import.py`
- CLI entrypoint: `build_benchmark_catalog.py`
- output file: `source-links/benchmarks/benchmark_results/benchmark_catalog.json`

Build/update the catalog:

```bash
python wordpress-site-factory/importers/build_benchmark_catalog.py \
  --source-dir C:/Projects/wordpressPlugins/source-links/benchmarks/benchmark_results \
  --output C:/Projects/wordpressPlugins/source-links/benchmarks/benchmark_results/benchmark_catalog.json \
  --summary
```

Behavior:

- parses Google Benchmark JSON (`context` + `benchmarks`) and generic record arrays
- extracts normalized latency/throughput metrics with category inference from file names
- skips malformed files without aborting the full run and reports them in `errors`

### Standard-oriented vector publication gate

The importer preserves an explicit per-record `publication` object. The shared
contract lives in
[benchmark-publication-contract.json](../../themisdb-benchmark-visualizer/includes/benchmark-publication-contract.json);
keep the plugin and factory directories together when using this importer.
The full field definitions and methodology requirements are documented in the
[Visualizer README](../../themisdb-benchmark-visualizer/README.md#vector-publication-contract-v1).

The catalog adds `publication_contract_version` and `publication_issues`, including
record indexes, source basenames and missing/invalid fields. Legacy measurements
remain measurements, not automatically certified End-to-End comparisons.
The PHP consumer validates independently, even if a catalog bypasses this builder.

For a publication candidate use a **separate directory** of normalized vector
records with explicit protocol metadata:

```powershell
python .\wordpress-site-factory\importers\build_benchmark_catalog.py `
  --source-dir C:\benchmarks\publication-candidate `
  --output C:\benchmarks\publication-candidate-catalog.json `
  --require-publication --summary
```

`--require-publication` exits nonzero before writing if there are file errors,
ineligible records or no records. Existing output stays unchanged. It checks
individual record eligibility, not whether two engines were actually measured;
the visualizer separately requires matching protocol/run metadata across engines.
The default import mode retains reference data and reports its eligibility issues.

Malformed, missing, negative and non-finite numeric measurements are no longer
silently converted into zero. Such a source file is reported in `errors`.
Unknown units are rejected for supported metrics. Google Benchmark error and
aggregate rows are omitted; bandwidth is not classified as memory usage.
The legacy Mermaid helper lists engines without declaring a fabricated winner.

This step changes publication semantics only. It does **not** modify runners in
the junction-linked ThemisDB repository, regenerate its current catalog, run a new
VectorDBBench experiment or import third-party benchmark reports.

Recommended separation of the test strategy:

1. **Correctness:** deterministic unit/integration tests; a failed correctness
   check blocks the associated benchmark's release regardless of speed.
2. **Internal performance:** Google Benchmark microbenchmarks, smoke checks and
   synthetic proxy workloads for regression detection, explicitly labeled as such.
3. **Comparative End-to-End:** actual database requests through a pinned common
   harness. Start with VectorDBBench, documented datasets/ground truth and a common
   recall target. Only comparable configurations enter shared task groups.
4. **Publication:** preserve raw artifacts and manifests, review methodology and
   reuse rights, run the publication gate, then display results with provenance.

Do not infer standards compliance from a comment in a runner configuration.
YCSB and LDBC-SNB can later receive separate versioned workload contracts rather
than being forced into the vector schema.

### Benchmark docs manifest

Benchmark reports from `source-links/benchmarks/docs` are indexed separately so
the content pipeline can import and classify them consistently:

- source parser: `benchmark_docs_manifest.py`
- output: `wordpress-site-factory/output/benchmark_docs_cache.json`
- captures:
  - title/slug/hash/mtime
  - historical marker (`is_historical`)
  - references to benchmark result files (for example `bench_query.smoke.json`)
  - references to expectation docs (`PERFORMANCE_EXPECTATION*.md`)

Build/update the benchmark docs manifest:

```bash
python wordpress-site-factory/importers/benchmark_docs_manifest.py \
  --docs-root C:/Projects/wordpressPlugins/source-links/benchmarks/docs \
  --repo-root C:/Projects/wordpressPlugins \
  --output C:/Projects/wordpressPlugins/wordpress-site-factory/output/benchmark_docs_cache.json \
  --summary
```

### Update-only helper for restricted production users

If WordPress credentials cannot create posts but may update existing ones, first
filter the benchmark docs manifest to existing posts only:

```bash
python wordpress-site-factory/importers/prepare_benchmark_docs_update_manifest.py \
  --manifest C:/Projects/wordpressPlugins/wordpress-site-factory/output/benchmark_docs_cache.json \
  --output C:/Projects/wordpressPlugins/wordpress-site-factory/output/benchmark_docs_existing_cache.json
```

Then run update-only import:

```bash
python wordpress-site-factory/importers/docs_import.py \
  --manifest C:/Projects/wordpressPlugins/wordpress-site-factory/output/benchmark_docs_existing_cache.json \
  --update-only --limit 20
```

### Validate benchmark docs against data and WordPress content

Use this validation pass to verify:

- whether benchmark docs reference existing and parseable benchmark result files,
- whether numeric/file statements in markdown are still present in the rendered WordPress draft content,
- whether numeric claims can be backed by metric values from related files in `benchmark_catalog.json`,
- and (CT/CB) whether quality is improving/regressing versus the previous validation snapshot.

```bash
python wordpress-site-factory/importers/benchmark_docs_validate.py \
  --docs-root C:/Projects/wordpressPlugins/source-links/benchmarks/docs \
  --catalog C:/Projects/wordpressPlugins/source-links/benchmarks/benchmark_results/benchmark_catalog.json \
  --repo-root C:/Projects/wordpressPlugins \
  --output C:/Projects/wordpressPlugins/wordpress-site-factory/output/benchmark_docs_validation_report.json \
  --previous-report C:/Projects/wordpressPlugins/wordpress-site-factory/output/benchmark_docs_validation_report.prev.json \
  --base-url http://localhost/wordpress \
  --summary
```

Important report keys:

- `docs_missing_related_files`: docs that mention benchmark files not present in catalog inventory
- `docs_only_invalid_related_files`: docs linked only to files that failed parsing
- `docs_with_missing_expectation_refs`: docs that refer to missing `PERFORMANCE_EXPECTATION*.md` files
- `comparability_score_global`: global category comparability score (0-100) derived from cross-engine task coverage
- `numeric_token_match_rate`: how many numeric claims from source markdown are still present in WP-rendered content
- `docs_with_unsupported_data_claims`: docs that still contain numeric claims not supported by related metric values
- `docs_without_supported_data_claims`: docs with valid related files but no numeric claim matched to related metrics
- `ctcb_evolution`: trend snapshot (`improving` / `stable` / `regressing`) with metric deltas against a previous report

## Runtime behavior (docs importer)

- Documents are imported via WordPress REST endpoints (`/wp-json/wp/v2/posts`), not via ZIP handoff to a server-side importer.
- Embedded media assets are uploaded individually to `/wp-json/wp/v2/media`.
- New documents default to `draft` unless the source metadata explicitly provides a valid publish status (`draft`, `pending`, `private`, `publish`).
- Post creation uses the authenticated current WordPress user as author when needed, avoiding cross-author create failures for restricted roles.
- Live runs perform an authentication preflight (`/wp/v2/users/me`) and fail early with a clear error if credentials are invalid.
- Taxonomy terms are prewarmed before live write batches to reduce per-document tag/category creation latency.
- The importer can also read legacy blog sources directly from `page-content-blog/sources` via `--blog-sources-root`, supporting both:
  - newer `<slug>/article.md` + `<slug>/meta.json` folders
  - older dated folders that contain one or more `.md` files
- For restricted production users, `--update-only` enforces update-only behavior and skips creates when no existing post is found.
- `recovery_manifest.py` inventories blog packages and approved public website documents without writing to WordPress. Its output keeps every missing item behind `draft-and-editorial-approval`, distinguishes production updates from local-only recovery, and marks duplicates for review.

Build the recovery manifest:

```bash
python wordpress-site-factory/importers/recovery_manifest.py \
  --output wordpress-site-factory/output/content_recovery_manifest.json \
  --csv-output wordpress-site-factory/output/content_recovery_packages.csv
```

Apply only candidates marked `create_missing_as_draft`. Without `--apply`, this is a
safe dry-run; the apply mode always forces `draft` and writes pages/posts to their
matching REST endpoint:

```bash
python wordpress-site-factory/importers/recovery_import.py \
  --bundle C:/path/to/content-recovery-batch-01/manifest.json \
  --base-url http://localhost/wordpress

python wordpress-site-factory/importers/recovery_import.py \
  --bundle C:/path/to/content-recovery-batch-01/manifest.json \
  --base-url http://localhost/wordpress \
  --apply
```

Build the normalized recovery package from the gated manifest:

```bash
python wordpress-site-factory/importers/recovery_package.py \
  --manifest wordpress-site-factory/output/content_recovery_manifest.json \
  --package-dir wordpress-site-factory/output/content-recovery-batch-01 \
  --zip wordpress-site-factory/output/content-recovery-batch-01.zip
```

The unmapped Office/PDF bridge is deliberately separate from WordPress writes:

```bash
python page-content-blog/convert_archiv_docx.py \
  --root page-content-blog/sources/_unmapped \
  --output-dir /tmp/unmapped-docx-converted

python page-content-blog/convert_archiv_binary.py \
  --root page-content-blog/sources/_unmapped \
  --output-dir /tmp/unmapped-binary-converted

python wordpress-site-factory/importers/docx_recovery_manifest.py \
  --converted-manifest /tmp/unmapped-converted-manifest.json \
  --output /tmp/binary-content-recovery-manifest.json \
  --csv-output /tmp/binary-content-recovery-queue.csv
```

DOCX/PPTX/PDF conversions never create WordPress entities directly. They are
deduplicated and scored first, then remain behind the same
`draft-and-editorial-approval` gate.

Canonical module feature recovery uses one article per source directory:

```bash
python wordpress-site-factory/importers/module_feature_manifest.py \
  --output wordpress-site-factory/output/module_feature_recovery_manifest.json \
  --csv-output wordpress-site-factory/output/module_feature_recovery_queue.csv

python wordpress-site-factory/importers/recovery_package.py \
  --manifest wordpress-site-factory/output/module_feature_recovery_manifest.json \
  --package-dir wordpress-site-factory/output/module-feature-recovery-batch \
  --zip wordpress-site-factory/output/module-feature-recovery-batch.zip
```

`security/FEATURES.md`, for example, maps to the canonical WordPress slug
`security-in-themisdb` rather than the source file's generic title slug.

Public documentation is classified separately from module feature content:

```bash
python wordpress-site-factory/importers/documentation_recovery_manifest.py \
  --output wordpress-site-factory/output/documentation_recovery_manifest.json \
  --csv-output wordpress-site-factory/output/documentation_recovery_queue.csv
```

Module supporting files are linked to an existing `<module>-in-themisdb`
article, navigation files remain indexes, maintainer/CI/report sources remain in
the repository, and only public/developer-review candidates enter a draft gate.

### Local WordPress credentials (XAMPP)

When `--base-url` points to `localhost` or `127.0.0.1`, the importer can auto-resolve local credentials from:

1. `.secure/.wp_connections.json` (default profile or `WP_CONNECTION_PROFILE`, when profile `wp_base` is local)
2. environment variables `WP_LOCAL_USER` and `WP_LOCAL_APP_PASSWORD`
3. optional file `.secure/site.local.json` (`wordpress.user`, `wordpress.app_password`)

This lets local tests use separate credentials from production `.secure/site.json`.
Application passwords are normalized before auth (whitespace removed), so
WordPress-formatted grouped app passwords remain valid.

### Legacy blog reimport mode

Use this mode to reimport blog posts that originate from the old `page-content-blog` pipeline:

```bash
python wordpress-site-factory/importers/docs_import.py \
  --blog-sources-root C:/Projects/wordpressPlugins/page-content-blog/sources \
  --dry-run --limit 10 --json
```

Then execute live:

```bash
python wordpress-site-factory/importers/docs_import.py \
  --blog-sources-root C:/Projects/wordpressPlugins/page-content-blog/sources \
  --limit 10
```

Update-only live run (recommended for constrained production credentials):

```bash
python wordpress-site-factory/importers/docs_import.py \
  --blog-sources-root C:/Projects/wordpressPlugins/page-content-blog/sources \
  --limit 10 --update-only
```
