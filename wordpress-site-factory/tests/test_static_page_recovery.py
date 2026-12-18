from __future__ import annotations

import importlib.util
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))
spec = importlib.util.spec_from_file_location("wordpress_pages", ROOT / "pages.py")
pages = importlib.util.module_from_spec(spec)
assert spec is not None and spec.loader is not None
spec.loader.exec_module(pages)


def test_static_sources_are_recovery_only_drafts():
    static_pages = pages.load_html_page_content()

    assert static_pages
    assert {page["status"] for page in static_pages} == {"draft"}
    assert all(page["recovery_only"] is True for page in static_pages)


def test_existing_functional_page_is_not_replaced_by_recovery_html(monkeypatch):
    calls = []
    existing = {"id": 42, "slug": "shop", "status": "publish"}
    monkeypatch.setattr(pages, "find_page_by_slug", lambda *args: existing)
    monkeypatch.setattr(pages, "resolve_parent_page_id", lambda *args: None)
    monkeypatch.setattr(pages, "rest_request", lambda *args, **kwargs: calls.append((args, kwargs)))

    result = pages.ensure_page(
        "http://localhost/wordpress",
        "user",
        "password",
        {
            "title": "Shop",
            "slug": "shop",
            "status": "draft",
            "content": "<h1>Legacy static shop</h1>",
            "recovery_only": True,
        },
    )

    assert result["action"] == "skipped-existing-recovery-source"
    assert result["id"] == 42
    assert calls == []


def test_missing_recovery_page_is_created_as_draft(monkeypatch):
    requests = []
    monkeypatch.setattr(pages, "find_page_by_slug", lambda *args: None)
    monkeypatch.setattr(pages, "resolve_parent_page_id", lambda *args: None)

    def fake_rest_request(*args, **kwargs):
        requests.append(kwargs.get("payload"))
        return {"id": 43, "slug": "shop", "status": "draft"}

    monkeypatch.setattr(pages, "rest_request", fake_rest_request)

    result = pages.ensure_page(
        "http://localhost/wordpress",
        "user",
        "password",
        {
            "title": "Shop",
            "slug": "shop",
            "status": "draft",
            "content": "[themisdb_shop]",
            "recovery_only": True,
        },
    )

    assert result["status"] == "draft"
    assert requests[0]["status"] == "draft"
