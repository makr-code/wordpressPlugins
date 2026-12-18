from __future__ import annotations

import argparse
import csv
import hashlib
import json
import re
from collections import Counter, defaultdict
from datetime import datetime, timezone
from pathlib import Path
from typing import Any, Dict, List

from docs_import import lint_markdown_document
from recovery_manifest import fetch_site_inventory, index_inventory

ROOT = Path(__file__).resolve().parents[1]
DEFAULT_CONVERTED_MANIFEST = ROOT / "output" / "unmapped-docx-converted" / "archive_docx_manifest.json"
DEFAULT_OUTPUT = ROOT / "output" / "docx_content_recovery_manifest.json"
DEFAULT_CSV = ROOT / "output" / "docx_content_recovery_queue.csv"


def normalize_title(value: Any) -> str:
    return re.sub(r"[^a-z0-9]+", " ", str(value or "").lower()).strip()


def editorial_reasons(title: str, markdown: str, lint: Dict[str, Any]) -> List[str]:
    reasons: List[str] = []
    normalized = normalize_title(title)
    if normalized in {"einleitung", "index", "index kompakt", "untitled"}:
        reasons.append("generic_title")
    if re.search(r"gemini export|folio|folie 1|fuehre eine|zeig[e]? das", normalized):
        reasons.append("raw_export_or_prompt_title")
    if re.search(r"podcast|episode|skript", normalized):
        reasons.append("script_or_podcast_format")
    if re.search(
        r"\b(produktionsreif|dsgvo|eu ai act|kritis|recht|compliance|souver[aä]nit[aä]t)\b",
        title + "\n" + markdown[:12000],
        flags=re.IGNORECASE,
    ):
        reasons.append("fact_or_legal_review")
    if not lint.get("ok"):
        reasons.append("markdown_lint_review")
    return sorted(set(reasons))


def build_docx_recovery_manifest(
    converted_manifest: Dict[str, Any] | List[Dict[str, Any]],
    local_inventory: Dict[str, Any],
    production_inventory: Dict[str, Any],
) -> Dict[str, Any]:
    rows = converted_manifest if isinstance(converted_manifest, list) else converted_manifest.get("files", [])
    if not isinstance(rows, list):
        rows = []
    local_index = index_inventory(local_inventory)
    production_index = index_inventory(production_inventory)
    content_hashes: Dict[str, List[str]] = defaultdict(list)
    title_groups: Dict[str, List[str]] = defaultdict(list)
    candidates: List[Dict[str, Any]] = []

    for row in rows:
        if "error" in row:
            continue
        source = Path(str(row.get("output") or ""))
        markdown = source.read_text(encoding="utf-8", errors="replace") if source.is_file() else ""
        text_hash = hashlib.sha256(markdown.encode("utf-8")).hexdigest()
        title = str(row.get("title") or source.stem)
        slug = str(row.get("slug") or "")
        normalized_title = normalize_title(title)
        content_hashes[text_hash].append(slug)
        title_groups[normalized_title].append(slug)
        lint = lint_markdown_document(markdown)
        reasons = editorial_reasons(title, markdown, lint)
        words = int(row.get("word_count") or 0)
        local = local_index["title"].get(normalized_title) or local_index["slug"].get(slug)
        production = production_index["title"].get(normalized_title) or production_index["slug"].get(slug)

        if not lint["ok"] or words < 100:
            bucket = "blocked-docx-review"
        elif reasons:
            bucket = "editorial-docx-review"
        elif words >= 800:
            bucket = "technical-docx-ready"
        else:
            bucket = "short-docx-review"

        candidates.append({
            "title": title,
            "slug": slug,
            "source_docx": row.get("source"),
            "converted_markdown": str(source),
            "source_sha256": row.get("source_sha256"),
            "markdown_sha256": text_hash,
            "word_count": words,
            "paragraph_count": row.get("paragraph_count"),
            "heading_count": row.get("heading_count"),
            "table_rows": row.get("table_rows"),
            "bucket": bucket,
            "editorial_reasons": reasons,
            "lint": lint,
            "action": "compare-existing-production" if production else "create-local-draft-after-human-review",
            "publication_gate": "draft-and-editorial-approval",
            "local": local,
            "production": production,
        })

    for candidate in candidates:
        duplicate_text = content_hashes.get(candidate["markdown_sha256"], [])
        duplicate_title = title_groups.get(normalize_title(candidate["title"]), [])
        candidate["duplicate_text_group"] = duplicate_text if len(duplicate_text) > 1 else []
        candidate["duplicate_title_group"] = duplicate_title if len(duplicate_title) > 1 else []
        if candidate["duplicate_text_group"]:
            candidate["bucket"] = "duplicate-docx-hold"
            candidate["action"] = "deduplicate-and-keep-canonical"

    return {
        "schema_version": 1,
        "generated_at": datetime.now(timezone.utc).isoformat(),
        "source_manifest": str(converted_manifest.get("manifest") or "") if isinstance(converted_manifest, dict) else "",
        "summary": {
            "candidates": len(candidates),
            "buckets": dict(Counter(item["bucket"] for item in candidates)),
            "actions": dict(Counter(item["action"] for item in candidates)),
            "production_title_matches": sum(bool(item["production"]) for item in candidates),
            "local_title_matches": sum(bool(item["local"]) for item in candidates),
            "duplicate_text_groups": sum(len(group) > 1 for group in content_hashes.values()),
            "duplicate_title_groups": sum(len(group) > 1 for group in title_groups.values()),
        },
        "candidates": candidates,
    }


def write_csv(manifest: Dict[str, Any], output_path: Path) -> None:
    output_path.parent.mkdir(parents=True, exist_ok=True)
    fields = [
        "title", "slug", "bucket", "action", "word_count", "heading_count",
        "table_rows", "editorial_reasons", "local_id", "local_link",
        "production_id", "production_link", "duplicate_text_group",
        "duplicate_title_group", "source_docx", "converted_markdown",
    ]
    with output_path.open("w", encoding="utf-8-sig", newline="") as handle:
        writer = csv.DictWriter(handle, fieldnames=fields)
        writer.writeheader()
        for item in manifest.get("candidates", []):
            local = item.get("local") or {}
            production = item.get("production") or {}
            writer.writerow({
                "title": item.get("title"),
                "slug": item.get("slug"),
                "bucket": item.get("bucket"),
                "action": item.get("action"),
                "word_count": item.get("word_count"),
                "heading_count": item.get("heading_count"),
                "table_rows": item.get("table_rows"),
                "editorial_reasons": "|".join(item.get("editorial_reasons") or []),
                "local_id": local.get("id"),
                "local_link": local.get("link"),
                "production_id": production.get("id"),
                "production_link": production.get("link"),
                "duplicate_text_group": "|".join(item.get("duplicate_text_group") or []),
                "duplicate_title_group": "|".join(item.get("duplicate_title_group") or []),
                "source_docx": item.get("source_docx"),
                "converted_markdown": item.get("converted_markdown"),
            })


def main() -> None:
    parser = argparse.ArgumentParser(description="Build gated recovery queue from converted DOCX sources")
    parser.add_argument("--converted-manifest", type=Path, default=DEFAULT_CONVERTED_MANIFEST)
    parser.add_argument("--local-base-url", default="http://localhost/wordpress")
    parser.add_argument("--production-base-url", default="https://themisdb.org")
    parser.add_argument("--skip-network", action="store_true")
    parser.add_argument("--output", type=Path, default=DEFAULT_OUTPUT)
    parser.add_argument("--csv-output", type=Path, default=DEFAULT_CSV)
    args = parser.parse_args()

    converted = json.loads(args.converted_manifest.read_text(encoding="utf-8"))
    if isinstance(converted, list):
        converted_rows = converted
    else:
        raise ValueError("Converted DOCX manifest must be a list")
    if args.skip_network:
        local = {"base_url": args.local_base_url, "records": [], "errors": ["network inventory skipped"]}
        production = {"base_url": args.production_base_url, "records": [], "errors": ["network inventory skipped"]}
    else:
        local = fetch_site_inventory(args.local_base_url)
        production = fetch_site_inventory(args.production_base_url)
    manifest = build_docx_recovery_manifest(converted_rows, local, production)
    manifest["source_manifest"] = str(args.converted_manifest.resolve())
    args.output.parent.mkdir(parents=True, exist_ok=True)
    args.output.write_text(json.dumps(manifest, ensure_ascii=False, indent=2), encoding="utf-8")
    write_csv(manifest, args.csv_output)
    print(json.dumps({"output": str(args.output), "csv": str(args.csv_output), "summary": manifest["summary"]}, ensure_ascii=False, indent=2))


if __name__ == "__main__":
    main()
