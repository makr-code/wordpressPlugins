from __future__ import annotations

import importlib.util
import sys
from pathlib import Path

MODULE_PATH = Path(__file__).resolve().parents[1] / "importers" / "documentation_recovery_manifest.py"
sys.path.insert(0, str(MODULE_PATH.parent))
spec = importlib.util.spec_from_file_location("documentation_recovery_manifest", MODULE_PATH)
documentation_recovery = importlib.util.module_from_spec(spec)
assert spec is not None and spec.loader is not None
spec.loader.exec_module(documentation_recovery)


def inventory(records=()):
    return {"records": list(records), "errors": []}


def test_public_module_source_links_to_canonical_wordpress_article(tmp_path):
    module = tmp_path / "security"
    module.mkdir()
    source = module / "API.md"
    source.write_text("# Security API\n\n" + ("Substantive documentation. " * 220), encoding="utf-8")

    result = documentation_recovery.build_documentation_recovery_manifest(
        tmp_path,
        inventory(),
        inventory([{"id": 5, "slug": "security-in-themisdb", "title": "Security in ThemisDB", "link": "/security"}]),
    )

    assert result["candidates"]
    candidate = result["candidates"][0]
    assert candidate["bucket"] == "module-supporting-source"
    assert candidate["canonical_module_slug"] == "security-in-themisdb"
    assert candidate["destination"]["id"] == 5


def test_website_source_remains_page_review(tmp_path):
    source_dir = tmp_path / "website"
    source_dir.mkdir()
    (source_dir / "overview.md").write_text(
        "# Public Overview\n\n" + ("Public narrative. " * 180),
        encoding="utf-8",
    )

    result = documentation_recovery.build_documentation_recovery_manifest(
        tmp_path,
        inventory(),
        inventory(),
    )

    candidate = result["candidates"][0]
    assert candidate["bucket"] == "website-source"
    assert candidate["action"] == "site-page-recovery-review"


def test_ci_cd_document_is_maintainer_source_not_wordpress_content(tmp_path):
    source_dir = tmp_path / "ci-cd"
    source_dir.mkdir()
    (source_dir / "workflow.md").write_text(
        "# CI Workflow\n\n" + ("Pipeline maintenance detail. " * 180),
        encoding="utf-8",
    )

    result = documentation_recovery.build_documentation_recovery_manifest(
        tmp_path,
        inventory(),
        inventory(),
    )

    candidate = result["candidates"][0]
    assert candidate["bucket"] == "maintainer-source-only"
    assert candidate["action"] == "keep-in-source-repository"


def test_translated_guides_are_developer_reference(tmp_path):
    source_dir = tmp_path / "de" / "guides"
    source_dir.mkdir(parents=True)
    (source_dir / "setup.md").write_text(
        "# Setup Guide\n\n" + ("Developer setup content. " * 180),
        encoding="utf-8",
    )

    result = documentation_recovery.build_documentation_recovery_manifest(
        tmp_path,
        inventory(),
        inventory(),
    )

    candidate = result["candidates"][0]
    assert candidate["bucket"] == "developer-reference-review"
    assert candidate["action"] == "link-or-draft-after-developer-review"


def test_top_level_maintainer_document_is_not_publication_candidate(tmp_path):
    (tmp_path / "MODULE_ISSUE_PORTFOLIO_BATCH_1.md").write_text(
        "# Module Portfolio\n\n" + ("Maintainer issue context. " * 180),
        encoding="utf-8",
    )

    result = documentation_recovery.build_documentation_recovery_manifest(
        tmp_path,
        inventory(),
        inventory(),
    )

    candidate = result["candidates"][0]
    assert candidate["bucket"] == "maintainer-source-only"
    assert candidate["recovery_tier"] == "hold-maintainer"
