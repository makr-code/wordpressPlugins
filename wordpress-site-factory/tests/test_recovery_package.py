from __future__ import annotations

import importlib.util
import json
import sys
from pathlib import Path

RECOVERY_PACKAGE_PATH = Path(__file__).resolve().parents[1] / "importers" / "recovery_package.py"
sys.path.insert(0, str(RECOVERY_PACKAGE_PATH.parent))
spec = importlib.util.spec_from_file_location("recovery_package", RECOVERY_PACKAGE_PATH)
recovery_package = importlib.util.module_from_spec(spec)
assert spec is not None and spec.loader is not None
spec.loader.exec_module(recovery_package)


def test_package_contains_only_ready_buckets(tmp_path):
    source = tmp_path / "article.md"
    source.write_text("# Package Candidate\n\n" + ("Substantive copy. " * 220), encoding="utf-8")
    manifest = {
        "candidates": [
            {
                "title": "Package Candidate",
                "slug": "package-candidate",
                "channel": "blog",
                "content_type": "post",
                "bucket": "package-ready",
                "action": "update_existing_dry_run",
                "publication_gate": "draft-and-editorial-approval",
                "source_path": str(source),
                "source_hash": "hash",
            },
            {
                "title": "Held Candidate",
                "slug": "held-candidate",
                "channel": "blog",
                "content_type": "post",
                "bucket": "sparse-review",
                "action": "hold_for_editorial_repair",
            },
            {
                "title": "Canonical Module",
                "slug": "module-in-themisdb",
                "channel": "module-feature",
                "content_type": "post",
                "bucket": "module-canonical",
                "action": "update_existing_dry_run",
                "publication_gate": "draft-and-editorial-approval",
                "source_path": str(source),
                "source_hash": "module-hash",
            },
        ]
    }

    result = recovery_package.build_package(manifest, tmp_path / "package")

    assert result["summary"]["documents"] == 2
    document = json.loads(
        (tmp_path / "package" / result["documents"][0]["document_file"]).read_text(encoding="utf-8")
    )
    assert document["publication_gate"] == "draft-and-editorial-approval"
    assert document["blocks"]
    assert "<p" in document["wordpress_html"]
