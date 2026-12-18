from __future__ import annotations

import importlib.util
import sys
from pathlib import Path

MODULE_PATH = Path(__file__).resolve().parents[1] / "importers" / "module_feature_manifest.py"
sys.path.insert(0, str(MODULE_PATH.parent))
spec = importlib.util.spec_from_file_location("module_feature_manifest", MODULE_PATH)
module_manifest = importlib.util.module_from_spec(spec)
assert spec is not None and spec.loader is not None
spec.loader.exec_module(module_manifest)


def inventory(records=()):
    return {"records": list(records), "errors": []}


def test_canonical_module_slug_uses_directory_name(tmp_path):
    module = tmp_path / "security"
    module.mkdir()
    (module / "FEATURES.md").write_text(
        "# Security capabilities\n\n"
        + ("Substantive feature documentation. " * 240),
        encoding="utf-8",
    )

    result = module_manifest.build_module_feature_manifest(
        tmp_path,
        inventory(),
        inventory(),
    )

    assert len(result["candidates"]) == 1
    candidate = result["candidates"][0]
    assert candidate["slug"] == "security-in-themisdb"
    assert candidate["title"] == "Security in ThemisDB"
    assert candidate["action"] == "create_missing_as_draft"
