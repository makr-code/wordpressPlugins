from __future__ import annotations

import argparse
import hashlib
import json
from pathlib import Path
from typing import Any, Dict, List

from docs_import import (
    DEFAULT_BASE_URL,
    DEFAULT_PASSWORD,
    DEFAULT_USER,
    resolve_runtime_credentials,
    rest_request,
)

ROOT = Path(__file__).resolve().parents[1]
DEFAULT_BATCH = ROOT.parent / "output" / "content-recovery-batch-01" / "manifest.json"


def load_batch(bundle_manifest: Path) -> Dict[str, Any]:
    payload = json.loads(bundle_manifest.read_text(encoding="utf-8"))
    if not isinstance(payload, dict) or not isinstance(payload.get("documents"), list):
        raise ValueError(f"Invalid recovery bundle manifest: {bundle_manifest}")
    return payload


def endpoint_for_type(content_type: str) -> str:
    return "wp-json/wp/v2/pages" if str(content_type or "").strip().lower() == "page" else "wp-json/wp/v2/posts"


def load_bundle_document(bundle_manifest: Path, entry: Dict[str, Any]) -> Dict[str, Any]:
    relative_path = Path(str(entry.get("document_file") or ""))
    document_path = relative_path if relative_path.is_absolute() else bundle_manifest.parent / relative_path
    document = json.loads(document_path.read_text(encoding="utf-8"))
    if not isinstance(document, dict):
        raise ValueError(f"Invalid recovery document: {document_path}")
    return document


def build_draft_payload(document: Dict[str, Any]) -> Dict[str, Any]:
    html = str(document.get("wordpress_html") or "").strip()
    if not html:
        raise ValueError(f"Recovery document has no HTML: {document.get('slug')}")
    source_hash = str(document.get("source_hash") or hashlib.sha256(html.encode("utf-8")).hexdigest())
    return {
        "title": str(document.get("title") or ""),
        "slug": str(document.get("slug") or ""),
        "status": "draft",
        "content": html,
        "meta_input": {
            "themisdb_source_path": str(document.get("source_path") or ""),
            "themisdb_document_hash": source_hash,
            "themisdb_recovery_action": str(document.get("action") or ""),
            "themisdb_recovery_bucket": str(document.get("bucket") or ""),
            "themisdb_recovery_gate": "draft-and-editorial-approval",
        },
    }


def find_existing(
    base_url: str,
    user: str,
    password: str,
    content_type: str,
    slug: str,
) -> Dict[str, Any] | None:
    endpoint = endpoint_for_type(content_type)
    records = rest_request(
        base_url,
        user,
        password,
        f"{endpoint}?slug={slug}&status=any&per_page=20&context=edit",
    )
    if not isinstance(records, list):
        return None
    for record in records:
        if str(record.get("slug") or "") == slug:
            return record
    return None


def apply_bundle(
    bundle_manifest: Path,
    base_url: str,
    user: str,
    password: str,
    apply: bool = False,
    limit: int | None = None,
) -> Dict[str, Any]:
    bundle = load_batch(bundle_manifest)
    entries = [
        entry
        for entry in bundle.get("documents", [])
        if entry.get("action") == "create_missing_as_draft"
    ]
    if limit is not None:
        entries = entries[:max(int(limit), 0)]

    results: List[Dict[str, Any]] = []
    failures: List[Dict[str, Any]] = []
    for entry in entries:
        slug = str(entry.get("slug") or "")
        content_type = str(entry.get("content_type") or "post")
        try:
            existing = find_existing(base_url, user, password, content_type, slug)
            document = load_bundle_document(bundle_manifest, entry)
            payload = build_draft_payload(document)
            if existing:
                existing_hash = str((existing.get("meta") or {}).get("themisdb_document_hash") or "")
                source_hash = str(document.get("source_hash") or "")
                existing_content = ""
                if isinstance(existing.get("content"), dict):
                    existing_content = str(
                        existing["content"].get("raw")
                        or existing["content"].get("rendered")
                        or ""
                    )
                should_refresh = (
                    entry.get("bucket") == "feature-teaser-ready"
                    and existing.get("status") == "draft"
                    and not (
                        existing_content == payload["content"]
                        or (existing_hash and existing_hash == source_hash)
                    )
                )
                if (
                    entry.get("bucket") == "feature-teaser-ready"
                    and existing.get("status") == "draft"
                    and (
                        existing_content == payload["content"]
                        or (existing_hash and existing_hash == source_hash)
                    )
                ):
                    results.append({
                        "slug": slug,
                        "content_type": content_type,
                        "action": "skip-current-feature-draft",
                        "existing_id": existing.get("id"),
                        "source_hash": source_hash,
                    })
                    continue
                if should_refresh:
                    if not apply:
                        results.append({
                            "slug": slug,
                            "content_type": content_type,
                            "action": "would-refresh-feature-draft",
                            "existing_id": existing.get("id"),
                            "status": "draft",
                            "html_length": len(payload["content"]),
                        })
                        continue
                    response = rest_request(
                        base_url,
                        user,
                        password,
                        f"{endpoint_for_type(content_type)}/{existing.get('id')}",
                        method="POST",
                        payload=payload,
                    )
                    results.append({
                        "slug": slug,
                        "content_type": content_type,
                        "action": "refreshed-feature-draft",
                        "id": response.get("id"),
                        "link": response.get("link"),
                        "status": response.get("status"),
                    })
                    continue
                results.append({
                    "slug": slug,
                    "content_type": content_type,
                    "action": "skip-existing",
                    "existing_id": existing.get("id"),
                })
                continue
            if not apply:
                results.append({
                    "slug": slug,
                    "content_type": content_type,
                    "action": "would-create-draft",
                    "endpoint": endpoint_for_type(content_type),
                    "title": payload["title"],
                    "html_length": len(payload["content"]),
                    "media_references": len(document.get("media_references") or []),
                    "status": payload["status"],
                })
                continue
            response = rest_request(
                base_url,
                user,
                password,
                endpoint_for_type(content_type),
                method="POST",
                payload=payload,
            )
            results.append({
                "slug": slug,
                "content_type": content_type,
                "action": "created-draft",
                "id": response.get("id"),
                "link": response.get("link"),
                "status": response.get("status"),
            })
        except Exception as exc:
            failures.append({
                "slug": slug,
                "content_type": content_type,
                "error": str(exc),
            })

    return {
        "apply": apply,
        "bundle": str(bundle_manifest),
        "selected": len(entries),
        "created": sum(item["action"] == "created-draft" for item in results),
        "would_create": sum(item["action"] == "would-create-draft" for item in results),
        "refreshed": sum(item["action"] == "refreshed-feature-draft" for item in results),
        "would_refresh": sum(item["action"] == "would-refresh-feature-draft" for item in results),
        "current": sum(item["action"] == "skip-current-feature-draft" for item in results),
        "skipped_existing": sum(item["action"] == "skip-existing" for item in results),
        "results": results,
        "failures": failures,
    }


def main() -> None:
    parser = argparse.ArgumentParser(description="Apply only missing WordPress recovery candidates as drafts")
    parser.add_argument("--bundle", type=Path, default=DEFAULT_BATCH)
    parser.add_argument("--base-url", default=DEFAULT_BASE_URL)
    parser.add_argument("--user", default=DEFAULT_USER)
    parser.add_argument("--password", default=DEFAULT_PASSWORD)
    parser.add_argument("--limit", type=int, default=None)
    parser.add_argument("--apply", action="store_true", help="Create drafts; omitted mode is dry-run")
    parser.add_argument("--json", action="store_true")
    args = parser.parse_args()

    credentials = resolve_runtime_credentials(args.base_url, args.user, args.password)
    result = apply_bundle(
        args.bundle.resolve(),
        args.base_url,
        credentials["user"],
        credentials["password"],
        apply=args.apply,
        limit=args.limit,
    )
    if args.json:
        print(json.dumps(result, ensure_ascii=False, indent=2))
    else:
        print(
            f"[recovery-import] apply={result['apply']} selected={result['selected']} "
            f"would_create={result['would_create']} created={result['created']} "
            f"would_refresh={result['would_refresh']} refreshed={result['refreshed']} "
            f"current={result['current']} "
            f"skipped={result['skipped_existing']} failures={len(result['failures'])}"
        )
    if result["failures"]:
        raise SystemExit(1)


if __name__ == "__main__":
    main()
