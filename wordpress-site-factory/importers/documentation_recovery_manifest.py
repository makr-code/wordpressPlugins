from __future__ import annotations

import argparse
import csv
import json
import re
from collections import Counter
from datetime import datetime, timezone
from pathlib import Path
from typing import Any, Dict, List

from docs_manifest import SOURCE_ROOT as DOCS_SOURCE_ROOT, build_manifest as build_docs_manifest
from recovery_manifest import fetch_site_inventory, index_inventory

ROOT = Path(__file__).resolve().parents[1]
DEFAULT_OUTPUT = ROOT / "output" / "documentation_recovery_manifest.json"
DEFAULT_CSV = ROOT / "output" / "documentation_recovery_queue.csv"


def canonical_module_slug(relative_path: str) -> str:
    parts = Path(str(relative_path or "")).parts
    return parts[0].replace("_", "-").lower() if parts else ""


def classify_public_doc_priority(relative_path: str) -> Dict[str, str]:
    lowered = str(relative_path or "").lower()
    root = lowered.split("/", 1)[0]
    name = Path(lowered).name
    maintainer_names = re.compile(
        r"ci|build|branch|workflow|documentation_|docs_|module_issue|pipeline_lessons|"
        r"implementation|rollback|enhancement|future_work|quality_control|testing_strategy|"
        r"github_settings|build_metadata"
    )
    maintainer_roots = {
        "ci-cd", "build", "implementation-history", "issues", "reports",
        "reviews", "audit-framework", "audit-reports", "testing",
    }
    operations_roots = {
        "architecture", "production", "operations", "operability", "security",
        "error_handling", "llm_orchestration", "troubleshooting", "migration",
        "deployment", "certification", "adr", "backup_recovery_system.md",
    }
    public_roots = {
        "compendium", "features", "guides", "knowledge-base", "tutorials",
        "showcases", "community", "use-cases", "glossary.md", "integration_guide.md",
        "edition_comparison.md", "quick_reference.md", "backup_recovery_system.md",
    }
    developer_roots = {
        "build-guide", "apis", "schemas", "model_cards", "de", "en", "fr",
    }

    if root in maintainer_roots or ("/" not in lowered and maintainer_names.search(name)):
        return {
            "recovery_tier": "hold-maintainer",
            "content_role": "maintainer-source",
        }
    if root in public_roots:
        return {
            "recovery_tier": "priority-1-public-guide",
            "content_role": "public-guide",
        }
    if root in operations_roots:
        return {
            "recovery_tier": "priority-2-operations",
            "content_role": "operations-reference",
        }
    if root in developer_roots or "/de/" in f"/{lowered}" or "/en/" in f"/{lowered}":
        return {
            "recovery_tier": "priority-3-developer-reference",
            "content_role": "developer-reference",
        }
    return {
        "recovery_tier": "priority-2-operations",
        "content_role": "standalone-reference",
    }


def classify_document(
    document: Dict[str, Any],
    production_index: Dict[str, Dict[str, Dict[str, Any]]],
    local_index: Dict[str, Dict[str, Dict[str, Any]]],
) -> Dict[str, Any]:
    relative = str(document.get("relative_path") or "")
    lowered = relative.lower()
    name = Path(relative).name.lower()
    module_slug = canonical_module_slug(relative)
    module_route = f"{module_slug}-in-themisdb" if module_slug else ""
    production = (
        production_index["slug"].get(module_route)
        if module_route
        else None
    )
    local = local_index["slug"].get(module_route) if module_route else None
    suitability = document.get("suitability") or {}
    size = int(document.get("size") or 0)
    priority = classify_public_doc_priority(relative)

    if "website/" in lowered:
        bucket = "website-source"
        action = "site-page-recovery-review"
        destination = production or local
    elif production and name not in {"index.md", "readme.md", "_footer.md"}:
        bucket = "module-supporting-source"
        action = "link-to-canonical-module"
        destination = production
    elif name in {"index.md", "readme.md", "_footer.md"}:
        bucket = "navigation-source"
        action = "navigation-or-index-only"
        destination = production or local
    elif (
        lowered.split("/", 1)[0] in {
            "archive", "audit-framework", "audit-reports", "build", "ci-cd",
            "implementation-history", "issues", "reports", "reviews", "tools",
        }
        or re.search(
            r"(^|/)(admin_tools|archive|audit|development|implementation|issues|"
            r"phase_reports|reports|reviews|tools)(/|$)",
            lowered,
        )
    ):
        bucket = "maintainer-source-only"
        action = "keep-in-source-repository"
        destination = None
    elif re.match(r"^(de|en)/", lowered):
        bucket = "developer-reference-review"
        action = "link-or-draft-after-developer-review"
        destination = None
    elif suitability.get("readiness") == "blocked" or size < 250:
        bucket = "blocked-doc-review"
        action = "hold-and-repair"
        destination = None
    else:
        bucket = "public-doc-review"
        action = "create-local-draft-after-human-review"
        destination = None
        if priority["recovery_tier"] == "hold-maintainer":
            bucket = "maintainer-source-only"
            action = "keep-in-source-repository"

    return {
        "title": document.get("title"),
        "slug": document.get("slug"),
        "source_class": document.get("source_class"),
        "relative_path": relative,
        "source_path": document.get("source_path"),
        "source_hash": document.get("hash"),
        "module": document.get("module"),
        "canonical_module_slug": module_route or None,
        "bucket": bucket,
        "action": action,
        "suitability": suitability,
        "size": size,
        "destination": destination,
        "publication_gate": "draft-and-editorial-approval",
        "recovery_tier": priority["recovery_tier"],
        "content_role": priority["content_role"],
    }


def build_documentation_recovery_manifest(
    source_root: Path,
    local_inventory: Dict[str, Any],
    production_inventory: Dict[str, Any],
) -> Dict[str, Any]:
    source_manifest = build_docs_manifest(source_root)
    public_documents = [
        document
        for document in source_manifest.get("documents", [])
        if document.get("source_class") == "public"
    ]
    local_index = index_inventory(local_inventory)
    production_index = index_inventory(production_inventory)
    candidates = [
        classify_document(document, production_index, local_index)
        for document in public_documents
    ]
    candidates.sort(key=lambda item: (item["bucket"], item["relative_path"]))
    return {
        "schema_version": 1,
        "generated_at": datetime.now(timezone.utc).isoformat(),
        "source_root": str(source_root),
        "summary": {
            "all_docs_documents": source_manifest.get("total_documents", 0),
            "public_candidates": len(candidates),
            "buckets": dict(Counter(item["bucket"] for item in candidates)),
            "actions": dict(Counter(item["action"] for item in candidates)),
            "with_canonical_module_destination": sum(
                bool(item.get("destination")) and item["bucket"] == "module-supporting-source"
                for item in candidates
            ),
            "public_doc_tiers": dict(Counter(
                item.get("recovery_tier")
                for item in candidates
                if item.get("bucket") in {"public-doc-review", "maintainer-source-only"}
            )),
        },
        "candidates": candidates,
    }


def write_csv(manifest: Dict[str, Any], output_path: Path) -> None:
    output_path.parent.mkdir(parents=True, exist_ok=True)
    fields = [
        "bucket", "action", "title", "slug", "relative_path", "source_hash",
        "recovery_tier", "content_role", "canonical_module_slug", "destination_id", "destination_slug",
        "destination_link", "publication_gate",
    ]
    with output_path.open("w", encoding="utf-8-sig", newline="") as handle:
        writer = csv.DictWriter(handle, fieldnames=fields)
        writer.writeheader()
        for item in manifest.get("candidates", []):
            destination = item.get("destination") or {}
            writer.writerow({
                "bucket": item.get("bucket"),
                "action": item.get("action"),
                "title": item.get("title"),
                "slug": item.get("slug"),
                "relative_path": item.get("relative_path"),
                "source_hash": item.get("source_hash"),
                "recovery_tier": item.get("recovery_tier"),
                "content_role": item.get("content_role"),
                "canonical_module_slug": item.get("canonical_module_slug"),
                "destination_id": destination.get("id"),
                "destination_slug": destination.get("slug"),
                "destination_link": destination.get("link"),
                "publication_gate": item.get("publication_gate"),
            })


def main() -> None:
    parser = argparse.ArgumentParser(description="Classify public documentation for WordPress recovery")
    parser.add_argument("--source-root", type=Path, default=DOCS_SOURCE_ROOT)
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
    manifest = build_documentation_recovery_manifest(args.source_root.resolve(), local, production)
    args.output.parent.mkdir(parents=True, exist_ok=True)
    args.output.write_text(json.dumps(manifest, ensure_ascii=False, indent=2), encoding="utf-8")
    write_csv(manifest, args.csv_output)
    print(json.dumps({"output": str(args.output), "csv": str(args.csv_output), "summary": manifest["summary"]}, ensure_ascii=False, indent=2))


if __name__ == "__main__":
    main()
