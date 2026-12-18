from __future__ import annotations

import importlib.util
import sys
from pathlib import Path

DOCX_RECOVERY_PATH = Path(__file__).resolve().parents[1] / "importers" / "docx_recovery_manifest.py"
sys.path.insert(0, str(DOCX_RECOVERY_PATH.parent))
spec = importlib.util.spec_from_file_location("docx_recovery_manifest", DOCX_RECOVERY_PATH)
docx_recovery = importlib.util.module_from_spec(spec)
assert spec is not None and spec.loader is not None
spec.loader.exec_module(docx_recovery)


def inventory(records=()):
    return {"records": list(records), "errors": []}


def test_docx_manifest_matches_production_and_holds_editorial_claims(tmp_path):
    markdown = tmp_path / "article.md"
    markdown.write_text(
        "# Strategic DSGVO Analysis\n\n"
        + ("The production-ready architecture requires legal review. " * 220),
        encoding="utf-8",
    )
    converted = [{
        "source": "article.docx",
        "output": str(markdown),
        "title": "Strategic DSGVO Analysis",
        "slug": "strategic-dsgvo-analysis",
        "word_count": 1540,
        "paragraph_count": 2,
        "heading_count": 1,
        "table_rows": 0,
        "source_sha256": "source",
    }]

    result = docx_recovery.build_docx_recovery_manifest(
        converted,
        inventory(),
        inventory([{
            "id": 5,
            "title": "Strategic DSGVO Analysis",
            "slug": "strategic-dsgvo-analysis",
            "link": "/existing",
        }]),
    )

    candidate = result["candidates"][0]
    assert candidate["action"] == "compare-existing-production"
    assert candidate["bucket"] == "editorial-docx-review"
    assert "fact_or_legal_review" in candidate["editorial_reasons"]
    assert candidate["publication_gate"] == "draft-and-editorial-approval"


def test_exact_docx_duplicates_are_held(tmp_path):
    first = tmp_path / "first.md"
    second = tmp_path / "second.md"
    body = "# Duplicate\n\n" + ("Long body. " * 180)
    first.write_text(body, encoding="utf-8")
    second.write_text(body, encoding="utf-8")
    converted = [
        {"source": "a.docx", "output": str(first), "title": "Duplicate", "slug": "duplicate-a", "word_count": 360, "heading_count": 1, "table_rows": 0},
        {"source": "b.docx", "output": str(second), "title": "Duplicate", "slug": "duplicate-b", "word_count": 360, "heading_count": 1, "table_rows": 0},
    ]

    result = docx_recovery.build_docx_recovery_manifest(converted, inventory(), inventory())

    assert result["summary"]["duplicate_text_groups"] == 1
    assert all(item["bucket"] == "duplicate-docx-hold" for item in result["candidates"])
