from __future__ import annotations

import importlib.util
import json
import sys
from pathlib import Path

RECOVERY_IMPORT_PATH = Path(__file__).resolve().parents[1] / "importers" / "recovery_import.py"
sys.path.insert(0, str(RECOVERY_IMPORT_PATH.parent))
spec = importlib.util.spec_from_file_location("recovery_import", RECOVERY_IMPORT_PATH)
recovery_import = importlib.util.module_from_spec(spec)
assert spec is not None and spec.loader is not None
spec.loader.exec_module(recovery_import)


def test_draft_payload_never_inherits_publish_status():
    payload = recovery_import.build_draft_payload({
        "title": "Safe Draft",
        "slug": "safe-draft",
        "status": "publish",
        "wordpress_html": "<h2>Safe</h2><p>Draft body.</p>",
        "source_path": "/source.md",
        "source_hash": "hash",
        "action": "create_missing_as_draft",
        "bucket": "approved-public-source",
    })

    assert payload["status"] == "draft"
    assert payload["meta_input"]["themisdb_recovery_gate"] == "draft-and-editorial-approval"
    assert payload["content"].startswith("<h2>")


def test_content_type_selects_correct_rest_endpoint():
    assert recovery_import.endpoint_for_type("page") == "wp-json/wp/v2/pages"
    assert recovery_import.endpoint_for_type("post") == "wp-json/wp/v2/posts"


def test_dry_run_only_selects_missing_draft_candidates(tmp_path, monkeypatch):
    documents_dir = tmp_path / "documents"
    documents_dir.mkdir()
    (documents_dir / "001-page.json").write_text(
        json.dumps({
            "title": "Recovery Page",
            "slug": "recovery-page",
            "content_type": "page",
            "wordpress_html": "<p>Recovered</p>",
            "source_hash": "hash",
            "action": "create_missing_as_draft",
            "bucket": "approved-public-source",
        }),
        encoding="utf-8",
    )
    bundle = {
        "documents": [
            {
                "title": "Recovery Page",
                "slug": "recovery-page",
                "content_type": "page",
                "action": "create_missing_as_draft",
                "document_file": "documents/001-page.json",
            },
            {
                "title": "Existing Page",
                "slug": "existing-page",
                "content_type": "page",
                "action": "update_existing_dry_run",
                "document_file": "documents/missing.json",
            },
        ]
    }
    manifest = tmp_path / "manifest.json"
    manifest.write_text(json.dumps(bundle), encoding="utf-8")
    monkeypatch.setattr(recovery_import, "find_existing", lambda *args: None)

    result = recovery_import.apply_bundle(manifest, "http://localhost", "user", "password")

    assert result["selected"] == 1
    assert result["would_create"] == 1
    assert result["created"] == 0
    assert result["results"][0]["endpoint"] == "wp-json/wp/v2/pages"


def test_dry_run_reports_existing_slug_without_writing(tmp_path, monkeypatch):
    documents_dir = tmp_path / "documents"
    documents_dir.mkdir()
    (documents_dir / "001-page.json").write_text(
        json.dumps({
            "title": "Existing Page",
            "slug": "existing-page",
            "wordpress_html": "<p>Recovered</p>",
            "source_hash": "hash",
            "action": "create_missing_as_draft",
            "bucket": "approved-public-source",
        }),
        encoding="utf-8",
    )
    manifest = tmp_path / "manifest.json"
    manifest.write_text(json.dumps({
        "documents": [{
            "title": "Existing Page",
            "slug": "existing-page",
            "content_type": "page",
            "action": "create_missing_as_draft",
            "document_file": "documents/001-page.json",
        }]
    }), encoding="utf-8")
    monkeypatch.setattr(
        recovery_import,
        "find_existing",
        lambda *args: {"id": 42, "slug": "existing-page"},
    )

    result = recovery_import.apply_bundle(manifest, "http://localhost", "user", "password")

    assert result["skipped_existing"] == 1
    assert result["would_create"] == 0
    assert result["results"][0]["existing_id"] == 42


def test_existing_feature_teaser_draft_is_safe_to_refresh(tmp_path, monkeypatch):
    documents_dir = tmp_path / "documents"
    documents_dir.mkdir()
    (documents_dir / "001-post.json").write_text(
        json.dumps({
            "title": "Feature Draft",
            "slug": "feature-draft",
            "wordpress_html": "<p>Canonical feature source</p>",
            "source_hash": "hash",
            "action": "create_missing_as_draft",
            "bucket": "feature-teaser-ready",
        }),
        encoding="utf-8",
    )
    manifest = tmp_path / "manifest.json"
    manifest.write_text(json.dumps({
        "documents": [{
            "title": "Feature Draft",
            "slug": "feature-draft",
            "content_type": "post",
            "bucket": "feature-teaser-ready",
            "action": "create_missing_as_draft",
            "document_file": "documents/001-post.json",
        }]
    }), encoding="utf-8")
    monkeypatch.setattr(
        recovery_import,
        "find_existing",
        lambda *args: {"id": 77, "slug": "feature-draft", "status": "draft"},
    )

    result = recovery_import.apply_bundle(manifest, "http://localhost", "user", "password")

    assert result["would_refresh"] == 1
    assert result["results"][0]["action"] == "would-refresh-feature-draft"


def test_matching_feature_teaser_hash_skips_current_draft(tmp_path, monkeypatch):
    documents_dir = tmp_path / "documents"
    documents_dir.mkdir()
    (documents_dir / "001-post.json").write_text(
        json.dumps({
            "title": "Feature Draft",
            "slug": "feature-draft",
            "wordpress_html": "<p>Canonical feature source</p>",
            "source_hash": "same-hash",
            "action": "create_missing_as_draft",
            "bucket": "feature-teaser-ready",
        }),
        encoding="utf-8",
    )
    manifest = tmp_path / "manifest.json"
    manifest.write_text(json.dumps({
        "documents": [{
            "title": "Feature Draft",
            "slug": "feature-draft",
            "content_type": "post",
            "bucket": "feature-teaser-ready",
            "action": "create_missing_as_draft",
            "document_file": "documents/001-post.json",
        }]
    }), encoding="utf-8")
    monkeypatch.setattr(
        recovery_import,
        "find_existing",
        lambda *args: {
            "id": 77,
            "slug": "feature-draft",
            "status": "draft",
            "meta": {"themisdb_document_hash": "same-hash"},
            "content": {"raw": "<p>Different old content</p>"},
        },
    )

    result = recovery_import.apply_bundle(manifest, "http://localhost", "user", "password", apply=True)

    assert result["created"] == 0
    assert result["refreshed"] == 0
    assert result["current"] == 1
