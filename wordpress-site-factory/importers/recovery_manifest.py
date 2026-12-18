from __future__ import annotations

import argparse
import csv
import json
import re
from collections import Counter, defaultdict
from datetime import datetime, timezone
from pathlib import Path
from typing import Any, Dict, Iterable, List

import requests

from docs_import import (
    BLOG_SOURCES_PATH,
    build_blog_documents_from_sources,
    has_mojibake_signature,
    lint_markdown_document,
)
from docs_manifest import SOURCE_ROOT as DOCS_SOURCE_ROOT, build_manifest as build_docs_manifest

ROOT = Path(__file__).resolve().parents[1]
DEFAULT_OUTPUT = ROOT / "output" / "content_recovery_manifest.json"
DEFAULT_CSV_OUTPUT = ROOT / "output" / "content_recovery_packages.csv"
REST_TIMEOUT_SECONDS = 60


def normalize_title(value: Any) -> str:
    return re.sub(r"[^a-z0-9]+", " ", str(value or "").lower()).strip()


def normalize_html_title(value: Any) -> str:
    text = re.sub(r"<[^>]+>", "", str(value or ""))
    return normalize_title(text)


def fetch_site_inventory(base_url: str) -> Dict[str, Any]:
    base_url = str(base_url or "").rstrip("/")
    records: List[Dict[str, Any]] = []
    errors: List[str] = []
    for post_type in ("posts", "pages"):
        page = 1
        while True:
            url = (
                f"{base_url}/wp-json/wp/v2/{post_type}"
                f"?status=publish&per_page=100&page={page}"
                "&_fields=id,title,slug,link,status"
            )
            try:
                response = requests.get(url, timeout=REST_TIMEOUT_SECONDS)
            except requests.RequestException as exc:
                errors.append(f"{post_type}:{page}:{exc}")
                break
            if response.status_code == 400:
                break
            if not response.ok:
                errors.append(f"{post_type}:{page}:http_{response.status_code}")
                break
            payload = response.json()
            if not isinstance(payload, list):
                errors.append(f"{post_type}:{page}:invalid_payload")
                break
            for item in payload:
                title = item.get("title", {})
                title = title.get("rendered", "") if isinstance(title, dict) else title
                records.append({
                    "id": item.get("id"),
                    "title": str(title or ""),
                    "slug": str(item.get("slug") or ""),
                    "link": str(item.get("link") or ""),
                    "type": "post" if post_type == "posts" else "page",
                    "status": str(item.get("status") or "publish"),
                })
            if len(payload) < 100:
                break
            page += 1
    return {
        "base_url": base_url,
        "records": records,
        "errors": errors,
    }


def index_inventory(inventory: Dict[str, Any]) -> Dict[str, Dict[str, Dict[str, Any]]]:
    by_slug: Dict[str, Dict[str, Any]] = {}
    by_title: Dict[str, Dict[str, Any]] = {}
    for record in inventory.get("records", []):
        slug = str(record.get("slug") or "").strip()
        title = normalize_html_title(record.get("title"))
        if slug and slug not in by_slug:
            by_slug[slug] = record
        if title and title not in by_title:
            by_title[title] = record
    return {"slug": by_slug, "title": by_title}


def find_existing(document: Dict[str, Any], inventory: Dict[str, Any]) -> Dict[str, Any] | None:
    index = index_inventory(inventory)
    slug = str(document.get("slug") or "").strip()
    title = normalize_title(document.get("title"))
    return index["slug"].get(slug) or index["title"].get(title)


def classify_blog_document(document: Dict[str, Any]) -> Dict[str, Any]:
    suitability = document.get("suitability") if isinstance(document.get("suitability"), dict) else {}
    metrics = (
        document.get("metadata", {}).get("frontpage_metrics", {})
        if isinstance(document.get("metadata"), dict)
        else {}
    )
    words = int(metrics.get("words") or 0)
    flags = list(suitability.get("review_flags") or [])
    source_path = Path(str(document.get("source_path") or ""))
    text = source_path.read_text(encoding="utf-8", errors="replace") if source_path.is_file() else ""
    if has_mojibake_signature(text[:4000]):
        if "encoding_review" not in flags:
            flags.append("encoding_review")
    source_lint = lint_markdown_document(
        text,
        current_relative_path=source_path.name,
    )
    if (
        suitability.get("readiness") == "blocked"
        or "invalid_title" in flags
        or not source_lint["ok"]
    ):
        bucket = "blocked-review"
    elif words >= 800 and not flags:
        bucket = "package-ready"
    elif re.match(r"^\s*pressemitteilung\s*:", str(document.get("title") or ""), flags=re.IGNORECASE):
        bucket = "compact-press-review"
    elif (
        words >= 150
        and "mermaid" in source_lint["block_types"]
        and "list" in source_lint["block_types"]
        and source_path.parent.joinpath("meta.json").is_file()
    ):
        try:
            meta = json.loads(source_path.parent.joinpath("meta.json").read_text(encoding="utf-8"))
        except Exception:
            meta = {}
        if str(meta.get("source") or "") == "generated-local-feature-export":
            bucket = "feature-teaser-ready"
        elif words >= 300:
            bucket = "editorial-review"
        elif text:
            bucket = "sparse-review"
        else:
            bucket = "unreadable"
    elif words >= 300:
        bucket = "editorial-review"
    elif text:
        bucket = "sparse-review"
    else:
        bucket = "unreadable"
    return {
        "bucket": bucket,
        "words": words,
        "flags": sorted(set(flags)),
        "media_files": int(metrics.get("media_files") or 0),
        "lint": source_lint,
    }


def recovery_action(
    local: Dict[str, Any] | None,
    production: Dict[str, Any] | None,
    bucket: str,
) -> str:
    if bucket == "blocked-review":
        return "hold_for_editorial_repair"
    if production:
        return "update_existing_dry_run"
    if local:
        return "restore_production_as_draft"
    return "create_missing_as_draft"


def classify_editorial_review(
    document: Dict[str, Any],
    classification: Dict[str, Any],
) -> Dict[str, Any]:
    title = str(document.get("title") or "").strip()
    normalized_title = normalize_title(title)
    source_path = Path(str(document.get("source_path") or ""))
    text = source_path.read_text(encoding="utf-8", errors="replace") if source_path.is_file() else ""
    reasons: List[str] = []

    if normalized_title in {"einleitung", "index", "index kompakt", "untitled"}:
        reasons.append("generic_title")
    if re.search(r"gemini export|export \d|fuehre eine|zeig[e]? das|\\.\\._|\\.\\.\\.$", normalized_title):
        reasons.append("prompt_or_raw_export_title")
    if re.search(r"podcast|episode|skript", normalized_title):
        reasons.append("script_or_podcast_format")
    if re.search(
        r"\b(produktionsreif|production.ready|rechtsdogmatisch|compliance|dsgvo|eu ai act|"
        r"krisis|datensouver[aä]nit[aä]t|23[,.]9|milliard|mrd)\b",
        title + "\n" + text[:12000],
        flags=re.IGNORECASE,
    ):
        reasons.append("claims_require_fact_or_legal_review")
    if re.search(
        r"\b\d+(?:[,.]\d+)?\s*(?:%|mrd|millionen|nodes|gb|tb|ms|sekunden?)\b",
        text[:12000],
        flags=re.IGNORECASE,
    ):
        reasons.append("quantitative_claims_require_validation")
    words = int(classification.get("words") or 0)
    if words < 500:
        reasons.append("under_500_words")

    if re.match(r"^\s*pressemitteilung\s*:", title, flags=re.IGNORECASE):
        reasons.append("release_claims_require_fact_check")
        disposition = "release-fact-check"
        priority = "high"
    elif "generic_title" in reasons or "prompt_or_raw_export_title" in reasons:
        disposition = "hold-archive-or-rename"
        priority = "high"
    elif "script_or_podcast_format" in reasons:
        disposition = "editorial-format-decision"
        priority = "high"
    elif "claims_require_fact_or_legal_review" in reasons or "quantitative_claims_require_validation" in reasons:
        disposition = "fact-and-legal-review"
        priority = "high"
    elif "under_500_words" in reasons:
        disposition = "expand-or-archive"
        priority = "medium"
    else:
        disposition = "editorial-length-and-headline-review"
        priority = "medium"

    return {
        "reasons": reasons,
        "disposition": disposition,
        "priority": priority,
        "human_approval_required": True,
    }


def build_recovery_manifest(
    blog_documents: Iterable[Dict[str, Any]],
    website_documents: Iterable[Dict[str, Any]],
    local_inventory: Dict[str, Any],
    production_inventory: Dict[str, Any],
) -> Dict[str, Any]:
    candidates: List[Dict[str, Any]] = []
    source_hashes: Dict[str, List[str]] = defaultdict(list)

    for document in blog_documents:
        classification = classify_blog_document(document)
        if classification["bucket"] in {"editorial-review", "compact-press-review"}:
            classification["editorial"] = classify_editorial_review(document, classification)
        local = find_existing(document, local_inventory)
        production = find_existing(document, production_inventory)
        source_hash = str(document.get("hash") or "")
        source_hashes[source_hash].append(str(document.get("slug") or document.get("title") or ""))
        candidates.append({
            "channel": "blog",
            "content_type": "post",
            "title": document.get("title"),
            "slug": document.get("slug"),
            "source_path": document.get("source_path"),
            "source_hash": source_hash,
            "bucket": classification["bucket"],
            "suitability": document.get("suitability"),
            "classification": classification,
            "action": recovery_action(local, production, classification["bucket"]),
            "publication_gate": "draft-and-editorial-approval",
            "local": local,
            "production": production,
        })

    for document in website_documents:
        local = find_existing(document, local_inventory)
        production = find_existing(document, production_inventory)
        source_hash = str(document.get("hash") or "")
        source_hashes[source_hash].append(str(document.get("slug") or document.get("title") or ""))
        source_path = Path(str(document.get("source_path") or ""))
        source_text = source_path.read_text(encoding="utf-8", errors="replace") if source_path.is_file() else ""
        source_lint = lint_markdown_document(
            source_text,
            current_relative_path=str(document.get("relative_path") or source_path.name),
        )
        bucket = "approved-public-source" if source_lint["ok"] else "blocked-review"
        candidates.append({
            "channel": "public-website",
            "content_type": "page",
            "title": document.get("title"),
            "slug": document.get("slug"),
            "source_path": document.get("source_path"),
            "source_hash": source_hash,
            "bucket": bucket,
            "suitability": document.get("suitability"),
            "classification": {"flags": source_lint["issues"], "lint": source_lint},
            "action": recovery_action(local, production, bucket),
            "publication_gate": "draft-and-editorial-approval",
            "local": local,
            "production": production,
        })

    for candidate in candidates:
        duplicate_group = source_hashes.get(str(candidate.get("source_hash") or ""), [])
        candidate["duplicate_source_group"] = duplicate_group if len(duplicate_group) > 1 else []
        if (
            candidate.get("bucket") == "editorial-review"
            and candidate["duplicate_source_group"]
        ):
            editorial = candidate.setdefault("classification", {}).setdefault("editorial", {})
            editorial["reasons"] = sorted(set(
                list(editorial.get("reasons") or []) + ["duplicate_source_content"]
            ))
            editorial["disposition"] = "deduplicate-and-keep-canonical"
            editorial["priority"] = "high"

    return {
        "schema_version": 1,
        "generated_at": datetime.now(timezone.utc).isoformat(),
        "local_site": {
            "base_url": local_inventory.get("base_url"),
            "published_count": len(local_inventory.get("records", [])),
            "errors": local_inventory.get("errors", []),
        },
        "production_site": {
            "base_url": production_inventory.get("base_url"),
            "published_count": len(production_inventory.get("records", [])),
            "errors": production_inventory.get("errors", []),
        },
        "summary": {
            "candidates": len(candidates),
            "channels": dict(Counter(item["channel"] for item in candidates)),
            "buckets": dict(Counter(item["bucket"] for item in candidates)),
            "actions": dict(Counter(item["action"] for item in candidates)),
            "duplicate_groups": sum(
                1 for group in source_hashes.values() if group and len(group) > 1
            ),
            "editorial_dispositions": dict(Counter(
                (item.get("classification") or {}).get("editorial", {}).get("disposition")
                for item in candidates
                if (item.get("classification") or {}).get("editorial", {}).get("disposition")
            )),
        },
        "excluded_channels": [
            "source-links/data",
            "source-links/releases native binaries and staging trees",
            "source-links/docs/ARCHIVED and internal-only sources",
            "source-links benchmark raw result databases and logs",
            "page-content empty placeholders",
            "page-content binary-only packages until converted",
        ],
        "candidates": candidates,
    }


def default_empty_inventory(base_url: str) -> Dict[str, Any]:
    return {"base_url": base_url, "records": [], "errors": ["network inventory skipped"]}


def write_csv(manifest: Dict[str, Any], output_path: Path) -> None:
    output_path.parent.mkdir(parents=True, exist_ok=True)
    fields = [
        "channel", "content_type", "title", "slug", "bucket", "action",
        "publication_gate", "editorial_disposition", "editorial_priority",
        "editorial_reasons", "duplicate_source_group", "source_path",
        "source_hash", "local_id",
        "local_link", "production_id", "production_link",
    ]
    with output_path.open("w", encoding="utf-8-sig", newline="") as handle:
        writer = csv.DictWriter(handle, fieldnames=fields)
        writer.writeheader()
        for candidate in manifest.get("candidates", []):
            local = candidate.get("local") or {}
            production = candidate.get("production") or {}
            editorial = (candidate.get("classification") or {}).get("editorial") or {}
            writer.writerow({
                "channel": candidate.get("channel"),
                "content_type": candidate.get("content_type"),
                "title": candidate.get("title"),
                "slug": candidate.get("slug"),
                "bucket": candidate.get("bucket"),
                "action": candidate.get("action"),
                "publication_gate": candidate.get("publication_gate"),
                "editorial_disposition": editorial.get("disposition", ""),
                "editorial_priority": editorial.get("priority", ""),
                "editorial_reasons": "|".join(editorial.get("reasons") or []),
                "duplicate_source_group": "|".join(candidate.get("duplicate_source_group") or []),
                "source_path": candidate.get("source_path"),
                "source_hash": candidate.get("source_hash"),
                "local_id": local.get("id"),
                "local_link": local.get("link"),
                "production_id": production.get("id"),
                "production_link": production.get("link"),
            })


def main() -> None:
    parser = argparse.ArgumentParser(description="Build a gated WordPress content recovery manifest")
    parser.add_argument("--blog-sources", type=Path, default=BLOG_SOURCES_PATH)
    parser.add_argument("--docs-sources", type=Path, default=DOCS_SOURCE_ROOT)
    parser.add_argument("--local-base-url", default="http://localhost/wordpress")
    parser.add_argument("--production-base-url", default="https://themisdb.org")
    parser.add_argument("--skip-network", action="store_true")
    parser.add_argument("--output", type=Path, default=DEFAULT_OUTPUT)
    parser.add_argument("--csv-output", type=Path, default=DEFAULT_CSV_OUTPUT)
    args = parser.parse_args()

    blog_documents = build_blog_documents_from_sources(args.blog_sources.resolve())
    docs_manifest = build_docs_manifest(args.docs_sources.resolve())
    website_documents = [
        document
        for document in docs_manifest.get("documents", [])
        if document.get("source_class") == "public"
        and (document.get("suitability") or {}).get("readiness") == "ready"
        and (document.get("suitability") or {}).get("recommendation") == "import"
    ]

    if args.skip_network:
        local_inventory = default_empty_inventory(args.local_base_url)
        production_inventory = default_empty_inventory(args.production_base_url)
    else:
        local_inventory = fetch_site_inventory(args.local_base_url)
        production_inventory = fetch_site_inventory(args.production_base_url)

    manifest = build_recovery_manifest(
        blog_documents,
        website_documents,
        local_inventory,
        production_inventory,
    )
    args.output.parent.mkdir(parents=True, exist_ok=True)
    args.output.write_text(json.dumps(manifest, ensure_ascii=False, indent=2), encoding="utf-8")
    write_csv(manifest, args.csv_output)
    print(
        json.dumps(
            {
                "output": str(args.output),
                "csv_output": str(args.csv_output),
                "summary": manifest["summary"],
                "site_errors": {
                    "local": manifest["local_site"]["errors"],
                    "production": manifest["production_site"]["errors"],
                },
            },
            ensure_ascii=False,
            indent=2,
        )
    )


if __name__ == "__main__":
    main()
