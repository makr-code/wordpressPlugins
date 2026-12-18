from __future__ import annotations

import argparse
import csv
import json
from pathlib import Path
from typing import Any, Dict, List

from docs_import import lint_markdown_document
from docs_manifest import build_manifest as build_docs_manifest
from recovery_manifest import fetch_site_inventory, index_inventory

ROOT = Path(__file__).resolve().parents[1]
DEFAULT_SOURCE_ROOT = ROOT.parent / "source-links" / "src"
DEFAULT_OUTPUT = ROOT / "output" / "module_feature_recovery_manifest.json"
DEFAULT_CSV = ROOT / "output" / "module_feature_recovery_queue.csv"


def module_slug(relative_path: str) -> str:
    module = Path(str(relative_path or "")).parts[0]
    return module.replace("_", "-").strip().lower()


def module_title(slug: str) -> str:
    labels = {
        "aql": "AQL",
        "api": "API",
        "cdc": "CDC",
        "ai": "AI",
        "llm": "LLM",
        "llm-wiki": "LLM-Wiki",
        "llm-l-wiki": "LLM-L-Wiki",
        "rpc-grpc": "RPC-gRPC",
        "rag": "RAG",
    }
    label = labels.get(slug) or slug.replace("-", " ").title()
    return f"{label} in ThemisDB"


def build_module_feature_manifest(
    source_root: Path,
    local_inventory: Dict[str, Any],
    production_inventory: Dict[str, Any],
) -> Dict[str, Any]:
    source_manifest = build_docs_manifest(source_root)
    local_index = index_inventory(local_inventory)
    production_index = index_inventory(production_inventory)
    candidates: List[Dict[str, Any]] = []

    for document in source_manifest.get("documents", []):
        relative_path = str(document.get("relative_path") or "")
        if Path(relative_path).name.lower() != "features.md":
            continue
        slug_root = module_slug(relative_path)
        if not slug_root:
            continue
        source_path = Path(str(document.get("source_path") or ""))
        markdown = source_path.read_text(encoding="utf-8", errors="replace") if source_path.is_file() else ""
        lint = lint_markdown_document(markdown)
        canonical_slug = f"{slug_root}-in-themisdb"
        title = module_title(slug_root)
        local = local_index["slug"].get(canonical_slug)
        production = production_index["slug"].get(canonical_slug)
        suitability = document.get("suitability") or {}
        blocked = suitability.get("readiness") == "blocked" or not lint["ok"]
        bucket = "blocked-module-source" if blocked else "module-canonical"
        if production:
            action = "update_existing_dry_run"
        elif local:
            action = "restore_production_as_draft"
        else:
            action = "create_missing_as_draft"
        candidates.append({
            "channel": "module-feature",
            "content_type": "post",
            "title": title,
            "slug": canonical_slug,
            "module_slug": slug_root,
            "source_path": str(source_path),
            "relative_path": relative_path,
            "source_hash": document.get("hash"),
            "bucket": bucket,
            "suitability": suitability,
            "classification": {
                "lint": lint,
                "source_readiness": suitability.get("readiness"),
            },
            "action": action,
            "publication_gate": "draft-and-editorial-approval",
            "local": local,
            "production": production,
        })

    return {
        "schema_version": 1,
        "generated_at": __import__("datetime").datetime.now(
            __import__("datetime").timezone.utc
        ).isoformat(),
        "source_root": str(source_root),
        "summary": {
            "candidates": len(candidates),
            "buckets": {
                value: sum(item["bucket"] == value for item in candidates)
                for value in sorted({item["bucket"] for item in candidates})
            },
            "actions": {
                value: sum(item["action"] == value for item in candidates)
                for value in sorted({item["action"] for item in candidates})
            },
        },
        "candidates": candidates,
    }


def write_csv(manifest: Dict[str, Any], output_path: Path) -> None:
    output_path.parent.mkdir(parents=True, exist_ok=True)
    fields = [
        "module_slug", "title", "slug", "bucket", "action", "relative_path",
        "local_id", "local_link", "production_id", "production_link",
    ]
    with output_path.open("w", encoding="utf-8-sig", newline="") as handle:
        writer = csv.DictWriter(handle, fieldnames=fields)
        writer.writeheader()
        for item in manifest["candidates"]:
            local = item.get("local") or {}
            production = item.get("production") or {}
            writer.writerow({
                "module_slug": item["module_slug"],
                "title": item["title"],
                "slug": item["slug"],
                "bucket": item["bucket"],
                "action": item["action"],
                "relative_path": item["relative_path"],
                "local_id": local.get("id"),
                "local_link": local.get("link"),
                "production_id": production.get("id"),
                "production_link": production.get("link"),
            })


def main() -> None:
    parser = argparse.ArgumentParser(description="Build canonical module feature recovery manifest")
    parser.add_argument("--source-root", type=Path, default=DEFAULT_SOURCE_ROOT)
    parser.add_argument("--local-base-url", default="http://localhost/wordpress")
    parser.add_argument("--production-base-url", default="https://themisdb.org")
    parser.add_argument("--skip-network", action="store_true")
    parser.add_argument("--output", type=Path, default=DEFAULT_OUTPUT)
    parser.add_argument("--csv-output", type=Path, default=DEFAULT_CSV)
    args = parser.parse_args()

    if args.skip_network:
        local = {"records": [], "errors": ["network inventory skipped"]}
        production = {"records": [], "errors": ["network inventory skipped"]}
    else:
        local = fetch_site_inventory(args.local_base_url)
        production = fetch_site_inventory(args.production_base_url)
    manifest = build_module_feature_manifest(args.source_root.resolve(), local, production)
    args.output.parent.mkdir(parents=True, exist_ok=True)
    args.output.write_text(json.dumps(manifest, ensure_ascii=False, indent=2), encoding="utf-8")
    write_csv(manifest, args.csv_output)
    print(json.dumps({"output": str(args.output), "csv": str(args.csv_output), "summary": manifest["summary"]}, ensure_ascii=False, indent=2))


if __name__ == "__main__":
    main()
