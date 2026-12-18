from __future__ import annotations

import importlib.util
import sys
from pathlib import Path

RECOVERY_PATH = Path(__file__).resolve().parents[1] / "importers" / "recovery_manifest.py"
sys.path.insert(0, str(RECOVERY_PATH.parent))

spec = importlib.util.spec_from_file_location("recovery_manifest", RECOVERY_PATH)
recovery = importlib.util.module_from_spec(spec)
assert spec is not None and spec.loader is not None
spec.loader.exec_module(recovery)


def inventory(base_url, records):
    return {"base_url": base_url, "records": records, "errors": []}


def test_existing_production_content_is_update_only_and_gated(tmp_path):
    source = tmp_path / "guide.md"
    source.write_text("# ThemisDB Guide\n\nSafe public documentation.", encoding="utf-8")
    document = {
        "title": "ThemisDB Guide",
        "slug": "themisdb-guide",
        "hash": "same-hash",
        "source_path": str(source),
        "suitability": {"review_flags": []},
    }
    result = recovery.build_recovery_manifest(
        [],
        [document],
        inventory("local", [{"id": 1, "title": "ThemisDB Guide", "slug": "themisdb-guide", "link": "/local"}]),
        inventory("production", [{"id": 2, "title": "ThemisDB Guide", "slug": "themisdb-guide", "link": "/production"}]),
    )

    candidate = result["candidates"][0]
    assert candidate["action"] == "update_existing_dry_run"
    assert candidate["publication_gate"] == "draft-and-editorial-approval"
    assert candidate["production"]["id"] == 2


def test_local_only_content_is_recovered_as_draft(tmp_path):
    source = tmp_path / "article.md"
    source.write_text("# Missing Production Article\n\n" + ("Substantive text. " * 220), encoding="utf-8")
    document = {
        "title": "Missing Production Article",
        "slug": "missing-production-article",
        "source_path": str(source),
        "hash": "local-only",
        "metadata": {"frontpage_metrics": {"words": 440, "media_files": 0}},
        "suitability": {"review_flags": [], "readiness": "ready"},
    }
    result = recovery.build_recovery_manifest(
        [document],
        [],
        inventory("local", [{"id": 3, "title": "Missing Production Article", "slug": "missing-production-article"}]),
        inventory("production", []),
    )

    assert result["candidates"][0]["bucket"] == "editorial-review"
    assert result["candidates"][0]["action"] == "restore_production_as_draft"


def test_duplicate_source_hashes_are_reported_without_hiding_candidates():
    documents = [
        {"title": "A", "slug": "a", "hash": "duplicate", "source_path": "", "suitability": {}},
        {"title": "B", "slug": "b", "hash": "duplicate", "source_path": "", "suitability": {}},
    ]
    result = recovery.build_recovery_manifest(
        documents,
        [],
        inventory("local", []),
        inventory("production", []),
    )

    assert len(result["candidates"]) == 2
    assert result["summary"]["duplicate_groups"] == 1
    assert result["candidates"][0]["duplicate_source_group"] == ["a", "b"]


def test_blocked_blog_document_is_held_for_editorial_repair():
    document = {
        "title": "-->",
        "slug": "broken-title",
        "hash": "blocked",
        "source_path": "",
        "metadata": {"frontpage_metrics": {"words": 1200, "media_files": 0}},
        "suitability": {"review_flags": ["invalid_title"], "readiness": "blocked"},
    }
    result = recovery.build_recovery_manifest(
        [document],
        [],
        inventory("local", []),
        inventory("production", []),
    )

    assert result["candidates"][0]["bucket"] == "blocked-review"
    assert result["candidates"][0]["action"] == "hold_for_editorial_repair"


def test_editorial_review_explains_raw_export_and_claim_risks(tmp_path):
    source = tmp_path / "article.md"
    source.write_text(
        "# Gemini-Export 17. Oktober 2025\n\n"
        + ("Die produktionsreife DSGVO-Lösung erreicht 99,9 % Verfügbarkeit. " * 80),
        encoding="utf-8",
    )
    document = {
        "title": "Gemini-Export 17. Oktober 2025",
        "slug": "gemini-export",
        "hash": "editorial",
        "source_path": str(source),
        "metadata": {"frontpage_metrics": {"words": 640, "media_files": 0}},
        "suitability": {"review_flags": [], "readiness": "ready"},
    }
    result = recovery.build_recovery_manifest(
        [document],
        [],
        inventory("local", []),
        inventory("production", []),
    )

    editorial = result["candidates"][0]["classification"]["editorial"]
    assert editorial["disposition"] == "hold-archive-or-rename"
    assert "prompt_or_raw_export_title" in editorial["reasons"]
    assert "claims_require_fact_or_legal_review" in editorial["reasons"]
    assert editorial["human_approval_required"] is True


def test_generated_feature_teaser_is_short_form_ready(tmp_path):
    source = tmp_path / "article.md"
    source.write_text(
        "# Vector Feature\n\n"
        + ("A grounded feature explanation. " * 35)
        + "\n\n```mermaid\nflowchart LR\nA-->B\n```\n\n## Benefits\n\n- Fast\n- Explainable\n",
        encoding="utf-8",
    )
    (tmp_path / "meta.json").write_text(
        '{"source":"generated-local-feature-export"}',
        encoding="utf-8",
    )
    document = {
        "title": "Vector Feature",
        "slug": "vector-feature",
        "hash": "feature",
        "source_path": str(source),
        "metadata": {"frontpage_metrics": {"words": 180, "media_files": 0}},
        "suitability": {"review_flags": ["thin_content"], "readiness": "ready"},
    }
    result = recovery.build_recovery_manifest(
        [document],
        [],
        inventory("local", []),
        inventory("production", []),
    )

    assert result["candidates"][0]["bucket"] == "feature-teaser-ready"
    assert result["candidates"][0]["action"] == "create_missing_as_draft"


def test_press_release_has_own_short_form_review_gate(tmp_path):
    source = tmp_path / "release.md"
    source.write_text(
        "# Pressemitteilung: Release 2.0\n\n"
        + ("Concise release statement. " * 40),
        encoding="utf-8",
    )
    document = {
        "title": "Pressemitteilung: Release 2.0",
        "slug": "pressemitteilung-release-2-0",
        "hash": "release",
        "source_path": str(source),
        "metadata": {"frontpage_metrics": {"words": 160, "media_files": 0}},
        "suitability": {"review_flags": ["thin_content"], "readiness": "ready"},
    }
    result = recovery.build_recovery_manifest(
        [document],
        [],
        inventory("local", []),
        inventory("production", []),
    )

    candidate = result["candidates"][0]
    assert candidate["bucket"] == "compact-press-review"
    assert candidate["classification"]["editorial"]["disposition"] == "release-fact-check"
