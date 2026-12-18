from __future__ import annotations

import argparse
import json
import shutil
import zipfile
from pathlib import Path
from typing import Any, Dict, Iterable, List

from docs_import import (
    build_document_link_lookup,
    harden_article_html,
    normalize_markdown_to_target_blocks,
    render_target_blocks_to_html,
    repair_mojibake_text,
)

ROOT = Path(__file__).resolve().parents[1]
DEFAULT_RECOVERY_MANIFEST = ROOT / "output" / "content_recovery_manifest.json"
DEFAULT_PACKAGE_DIR = ROOT / "output" / "content-recovery-batch-01"
DEFAULT_ZIP = ROOT / "output" / "content-recovery-batch-01.zip"


def selected_candidates(manifest: Dict[str, Any]) -> List[Dict[str, Any]]:
    allowed = {"package-ready", "feature-teaser-ready", "module-canonical", "approved-public-source"}
    return [
        candidate
        for candidate in manifest.get("candidates", [])
        if candidate.get("bucket") in allowed
    ]


def collect_media(source: Path) -> List[str]:
    media_extensions = {
        ".png", ".jpg", ".jpeg", ".webp", ".gif", ".svg",
        ".mp3", ".m4a", ".wav", ".ogg", ".mp4", ".webm",
        ".pdf", ".docx",
    }
    return [
        str(path)
        for path in sorted(source.parent.rglob("*"))
        if path.is_file() and path.suffix.lower() in media_extensions
    ]


def build_package(
    manifest: Dict[str, Any],
    package_dir: Path,
    candidates: Iterable[Dict[str, Any]] | None = None,
) -> Dict[str, Any]:
    chosen = list(candidates if candidates is not None else selected_candidates(manifest))
    source_manifest_path = str(manifest.get("source_manifest") or "")
    link_lookup = build_document_link_lookup([
        {
            "relative_path": candidate.get("source_path") or "",
            "slug": candidate.get("slug") or "",
        }
        for candidate in manifest.get("candidates", [])
    ])

    if package_dir.exists():
        shutil.rmtree(package_dir)
    documents_dir = package_dir / "documents"
    documents_dir.mkdir(parents=True)
    records: List[Dict[str, Any]] = []

    for sequence, candidate in enumerate(chosen, start=1):
        source = Path(str(candidate.get("source_path") or ""))
        if not source.is_file():
            raise FileNotFoundError(f"Missing recovery source: {source}")
        markdown = repair_mojibake_text(source.read_text(encoding="utf-8", errors="replace"))
        blocks = normalize_markdown_to_target_blocks(
            markdown,
            current_relative_path=source.as_posix(),
            doc_lookup=link_lookup,
        )
        wordpress_html = render_target_blocks_to_html(
            blocks,
            current_relative_path=source.as_posix(),
            doc_lookup=link_lookup,
            base_url="https://themisdb.org",
        )
        wordpress_html = harden_article_html(
            wordpress_html,
            article_slug=str(candidate.get("slug") or ""),
        )
        media = collect_media(source)
        filename = f"{sequence:03d}-{candidate.get('slug') or 'document'}.json"
        document = {
            "sequence": sequence,
            "title": candidate.get("title"),
            "slug": candidate.get("slug"),
            "channel": candidate.get("channel"),
            "content_type": candidate.get("content_type"),
            "bucket": candidate.get("bucket"),
            "action": candidate.get("action"),
            "publication_gate": candidate.get("publication_gate"),
            "source_path": str(source),
            "source_hash": candidate.get("source_hash"),
            "local": candidate.get("local"),
            "production": candidate.get("production"),
            "suitability": candidate.get("suitability"),
            "classification": candidate.get("classification"),
            "media_references": media,
            "blocks": blocks,
            "wordpress_html": wordpress_html,
        }
        (documents_dir / filename).write_text(
            json.dumps(document, ensure_ascii=False, indent=2),
            encoding="utf-8",
        )
        records.append({
            "sequence": sequence,
            "title": document["title"],
            "slug": document["slug"],
            "channel": document["channel"],
            "content_type": document["content_type"],
            "bucket": document["bucket"],
            "action": document["action"],
            "publication_gate": document["publication_gate"],
            "source_path": document["source_path"],
            "source_hash": document["source_hash"],
            "local": document["local"],
            "production": document["production"],
            "document_file": f"documents/{filename}",
            "block_count": len(blocks),
            "html_length": len(wordpress_html),
            "media_references": len(media),
        })

    package_manifest = {
        "schema_version": 1,
        "name": "ThemisDB WordPress content recovery batch 01",
        "source_recovery_manifest": source_manifest_path,
        "policy": "read-only conversion; every new or changed entity requires editorial draft approval",
        "documents": records,
        "summary": {
            "documents": len(records),
            "channels": {
                channel: sum(item["channel"] == channel for item in records)
                for channel in sorted({item["channel"] for item in records})
            },
            "actions": {
                action: sum(item["action"] == action for item in records)
                for action in sorted({item["action"] for item in records})
            },
            "blocks": sum(item["block_count"] for item in records),
            "media_references": sum(item["media_references"] for item in records),
        },
    }
    (package_dir / "manifest.json").write_text(
        json.dumps(package_manifest, ensure_ascii=False, indent=2),
        encoding="utf-8",
    )
    return package_manifest


def zip_package(package_dir: Path, zip_path: Path) -> None:
    if zip_path.exists():
        zip_path.unlink()
    zip_path.parent.mkdir(parents=True, exist_ok=True)
    with zipfile.ZipFile(zip_path, "w", compression=zipfile.ZIP_DEFLATED, compresslevel=9) as archive:
        for path in sorted(package_dir.rglob("*")):
            if path.is_file():
                archive.write(path, path.relative_to(package_dir))


def main() -> None:
    parser = argparse.ArgumentParser(description="Package approved recovery candidates as normalized WordPress JSON")
    parser.add_argument("--manifest", type=Path, default=DEFAULT_RECOVERY_MANIFEST)
    parser.add_argument("--package-dir", type=Path, default=DEFAULT_PACKAGE_DIR)
    parser.add_argument("--zip", type=Path, default=DEFAULT_ZIP)
    args = parser.parse_args()

    recovery_manifest = json.loads(args.manifest.read_text(encoding="utf-8"))
    recovery_manifest["source_manifest"] = str(args.manifest.resolve())
    package_manifest = build_package(recovery_manifest, args.package_dir)
    zip_package(args.package_dir, args.zip)
    print(json.dumps({
        "package_dir": str(args.package_dir),
        "zip": str(args.zip),
        "summary": package_manifest["summary"],
    }, ensure_ascii=False, indent=2))


if __name__ == "__main__":
    main()
