from __future__ import annotations

import importlib.util
from pathlib import Path

FIXTURE_DIR = Path(__file__).parent / "fixtures" / "markdown_rendering"
DOCS_IMPORT_PATH = Path(__file__).resolve().parents[1] / "importers" / "docs_import.py"
DOCS_MANIFEST_PATH = Path(__file__).resolve().parents[1] / "importers" / "docs_manifest.py"

spec = importlib.util.spec_from_file_location("docs_import", DOCS_IMPORT_PATH)
docs_import = importlib.util.module_from_spec(spec)
assert spec is not None and spec.loader is not None
spec.loader.exec_module(docs_import)

manifest_spec = importlib.util.spec_from_file_location("docs_manifest", DOCS_MANIFEST_PATH)
docs_manifest = importlib.util.module_from_spec(manifest_spec)
assert manifest_spec is not None and manifest_spec.loader is not None
manifest_spec.loader.exec_module(docs_manifest)


def load_fixture(name: str) -> str:
    return (FIXTURE_DIR / name).read_text(encoding="utf-8")


def test_module_excerpt_replaces_raw_mixed_language_source_copy():
    excerpt = docs_import.normalize_document_excerpt(
        "Voice in ThemisDB",
        "Das Modul Voice stellt speech-driven interaction, session orchestration, and voice-runtime utilities. "
        "Fuer Querschnittskontext wird das Modul mit dem Compendium verknuepft. Kern-Features im Detail.",
        ["documentation", "voice"],
    )

    assert excerpt == (
        "Dokumentation zum Modul Voice: Architektur, zentrale Funktionen, "
        "Integrationspunkte und betriebliche Hinweise für ThemisDB."
    )


def test_editorial_excerpt_keeps_substantive_custom_summary():
    summary = "Beschreibt Aufbau, Konfiguration und typische Integrationswege des Voice-Moduls in ThemisDB."

    assert docs_import.normalize_document_excerpt("Voice in ThemisDB", summary, ["voice"]) == summary


def test_module_acronyms_are_normalized_in_titles():
    assert docs_import.normalize_document_title("Api in ThemisDB") == "API in ThemisDB"
    assert docs_import.normalize_document_title("Ai in ThemisDB") == "AI in ThemisDB"
    assert docs_import.normalize_document_title("Rag in ThemisDB") == "RAG in ThemisDB"
    assert docs_import.normalize_document_title("Ethics-Ai in ThemisDB") == "Ethics-AI in ThemisDB"


def test_missing_site_config_is_nonfatal_and_uses_safe_defaults(monkeypatch, tmp_path):
    monkeypatch.setattr(docs_import, "SITE_CONFIG_PATH", tmp_path / "missing-site.json")
    assert docs_import.load_site_config(required=False) == {}
    assert docs_import.get_runtime_site_setting("base_url", "http://localhost/wordpress") == "http://localhost/wordpress"
    assert docs_import.get_runtime_site_setting("rest_route_style", "wp-json") == "wp-json"


def test_default_manifest_root_scans_full_docs_tree():
    assert docs_manifest.DEFAULT_DOCS_ROOT.exists()
    assert docs_manifest.SOURCE_ROOT == docs_manifest.DEFAULT_DOCS_ROOT


def test_repair_mojibake_text_recovers_common_utf8_double_encoding():
    raw = "Das ist ein Ã¼berwachter Text mit â€“ und Ã¤hnlichen Zeichen."
    repaired = docs_import.repair_mojibake_text(raw)
    assert "überwachter" in repaired.lower()
    assert "–" in repaired
    assert "ähnlichen" in repaired.lower()


def test_mojibake_signature_detects_corrupted_source_text():
    assert docs_import.has_mojibake_signature("Die Ã¼berwachung ist kritisch.")
    assert docs_import.has_mojibake_signature("Das ist ein �berwachter Text.")
    assert not docs_import.has_mojibake_signature("Die Überwachung ist kritisch.")


def test_blog_document_evaluation_assigns_frontpage_tags(tmp_path):
    article = tmp_path / "2025-09-01-release" / "article.md"
    article.parent.mkdir()
    body = (
        "# Release Sicherheit\n\n"
        + "\n\n".join(f"## Abschnitt {index}\n\n" + ("Relevante Analyse. " * 220) for index in range(1, 7))
        + "\n\n## Quellen\n\n[Referenz](https://example.test/source)\n"
    )
    article.write_text(body, encoding="utf-8")
    for name in ("featured.png", "context-1.png", "example.mp4", "example.mp3"):
        (article.parent / name).write_bytes(b"media")
    (article.parent / "process.yaml").write_text(
        "quality_score: 92\nimpact_score: 90\nreadability_score: 88\n",
        encoding="utf-8",
    )

    evaluation = docs_import.evaluate_blog_document(article, body, article.parent.name, "Release Sicherheit")

    assert evaluation["score"] >= 88
    assert evaluation["tier"] == "hero"
    assert {"hero", "recommended", "announcement"}.issubset(evaluation["tags"])
    assert evaluation["metrics"]["media_files"] == 4


def test_good_markdown_renders_structured_html():
    html = docs_import.markdown_to_html(
        load_fixture("good.md"),
        current_relative_path="pages/good.md",
        doc_lookup={"about.md": "about-page", "docs/architecture.md": "architecture-page"},
        base_url="http://localhost/wordpress",
    )
    assert "<table>" in html
    assert "<h1>" not in html
    assert "<h2>" in html
    assert "<pre><code" in html
    assert "<blockquote>" in html
    assert "<!--" not in html
    assert "http://localhost/wordpress/about-page" in html


def test_bold_section_titles_bare_urls_and_references_are_semantic():
    html = docs_import.markdown_to_html(
        "**Warum dieses Thema wichtig ist.**\n\nText.\n\n## Quellen\n\n- https://example.test/source\n",
        current_relative_path="pages/structured.md",
        doc_lookup={},
        base_url="http://localhost/wordpress",
    )

    assert "<h2>Warum dieses Thema wichtig ist.</h2>" in html
    assert '<a href="https://example.test/source"' in html
    assert '<details class="tv3-references-details open">' in html
    assert 'class="ieee-references"' in html


def test_context_images_are_distributed_across_sections():
    html = "<h2>A</h2><p>One</p><h2>B</h2><p>Two</p><h2>C</h2><p>Three</p><h2>D</h2><p>Four</p>"
    figures = [f'<figure>IMAGE {index}</figure>' for index in range(2)]

    result = docs_import.distribute_context_images(html, figures)

    assert result.index("IMAGE 0") > result.index("<h2>A</h2>")
    assert result.index("IMAGE 1") > result.index("<h2>C</h2>")


def test_wikipedia_links_are_limited_and_skip_code_references_and_links():
    html = (
        '<p>WordPress und Markdown und WordPress.</p>'
        '<pre>Python WordPress</pre>'
        '<p><a href="https://example.test">YAML</a></p>'
        '<details><p>DSGVO</p></details>'
    )

    linked = docs_import.inject_wikipedia_links(html, max_links=8)

    assert linked.count("class=\"tv3-wikipedia-link\"") == 2
    assert linked.count("de.wikipedia.org/wiki/WordPress") == 1
    assert linked.count("de.wikipedia.org/wiki/Markdown") == 1
    assert 'data-wiki-language="de"' in linked
    assert 'data-wiki-page="WordPress"' in linked
    assert "<pre>Python WordPress</pre>" in linked
    assert "https://example.test" in linked
    assert 'href="https://de.wikipedia.org/wiki/Datenschutz-Grundverordnung"' not in linked


def test_wikipedia_injection_returns_original_when_no_terms_match():
    html = '<section><img src="https://example.test/image.jpg"></section><p>Neutraler Text.</p>'

    assert docs_import.inject_wikipedia_links(html) == html


def test_article_html_hardening_demotes_h1_and_secures_blank_links():
    html = '<h1>Duplicate title</h1><a href="https://example.test" target="_blank">Example</a>'

    result = docs_import.harden_article_html(html)

    assert "<h1" not in result
    assert "<h2>Duplicate title</h2>" in result
    assert 'rel="noopener noreferrer"' in result


def test_article_html_hardening_adds_wordpress_media_dimensions():
    source = "https://themisdb.org/wp-content/uploads/2026/04/example-640x360.png?resize=1"
    html = f'<img src="{source}" alt="Example" />'

    result = docs_import.harden_article_html(
        html,
        {"https://themisdb.org/wp-content/uploads/2026/04/example.png": (1920, 1080)},
    )

    assert 'width="1920"' in result
    assert 'height="1080"' in result


def test_article_html_hardening_resolves_module_markdown_links_to_github():
    html = (
        '<a href="./ARCHITECTURE.md">Architecture</a>'
        '<a href="./../../docs/compendium/docs/index.md#setup">Compendium</a>'
    )

    result = docs_import.harden_article_html(html, article_slug="acceleration-in-themisdb")

    assert (
        'href="https://github.com/makr-code/ThemisDB/blob/develop/'
        'src/acceleration/ARCHITECTURE.md"'
    ) in result
    assert (
        'href="https://github.com/makr-code/ThemisDB/blob/develop/'
        'docs/compendium/docs/index.md#setup"'
    ) in result


def test_article_html_hardening_updates_existing_themisdb_links_to_develop():
    html = '<a href="https://github.com/makr-code/ThemisDB/blob/main/src/cache/README.md">Cache</a>'

    result = docs_import.harden_article_html(html)

    assert "/blob/develop/src/cache/README.md" in result
    assert "/blob/main/" not in result


def test_article_html_hardening_repairs_legacy_llama_cpp_docs_path():
    html = (
        '<a href="https://github.com/makr-code/ThemisDB/blob/develop/'
        'docs/llama_cpp/README.md">Llama</a>'
    )

    result = docs_import.harden_article_html(html, article_slug="llama-cpp-in-themisdb")

    assert "/blob/develop/src/llama_cpp/README.md" in result
    assert "/blob/develop/docs/llama_cpp/" not in result


def test_article_html_hardening_resolves_benchmark_documentation_link():
    html = '<a href="README-DOCUMENTATION.md">Toolchain Guide</a>'

    result = docs_import.harden_article_html(
        html,
        article_slug="benchmark-query-performance-under-load",
    )

    assert "/blob/develop/docs/README-DOCUMENTATION.md" in result


def test_article_html_hardening_normalizes_themisdb_module_directory_names():
    html = '<a href="./README.md">Module</a>'

    result = docs_import.harden_article_html(html, article_slug="access-model-in-themisdb")

    assert "/blob/develop/src/access_model/README.md" in result
    assert "/blob/develop/src/access-model/" not in result


def test_article_html_hardening_rewrites_legacy_internal_routes():
    html = (
        '<a href="/products?edition=enterprise#modules">Products</a>'
        '<a href="https://www.themisdb.org/bestellung?product=community">Order</a>'
        '<a href="http://localhost/wordpress/analytics-module-roadmap">Roadmap</a>'
        '<a href="/analytics-module-roadmap">Analytics roadmap</a>'
    )

    result = docs_import.harden_article_html(html)

    assert 'href="/shop/?edition=enterprise#modules"' in result
    assert 'href="https://themisdb.org/order/?product=community"' in result
    assert 'href="http://localhost/wordpress/analytics-in-themisdb/"' in result
    assert 'href="/analytics-in-themisdb/"' in result


def test_markdown_title_ignores_comments_and_code_fences(tmp_path):
    article = tmp_path / "article.md"
    article.write_text(
        "<!-- teaser\n# -->\n\n```markdown\n# Wrong fenced title\n```\n\n"
        "# Real Article Title\n\nBody.\n",
        encoding="utf-8",
    )

    assert docs_import.extract_markdown_title(article) == "Real Article Title"


def test_markdown_table_merges_overwide_cells_deterministically():
    html = docs_import.markdown_to_html(
        "| Area | Notes |\n| --- | --- |\n| Runtime | value | extra detail |\n"
    )

    assert "<td>value extra detail</td>" in html
    assert "table" in docs_import.lint_markdown_document(
        "| Area | Notes |\n| --- | --- |\n| Runtime | value | extra detail |\n"
    )["block_types"]


def test_code_examples_with_script_tags_are_not_raw_html():
    lint = docs_import.lint_markdown_document(
        "# Safe code example\n\n```php\nreturn str_replace('<script ', '<script crossorigin=\\\"anonymous\\\" ', $tag);\n```\n"
    )

    assert lint["ok"] is True
    assert "unsafe_raw_html" not in lint["issues"]


def test_article_hardening_preserves_malformed_url_without_crashing():
    html = '<a href="http://[invalid">Malformed source link</a>'

    assert docs_import.harden_article_html(html) == html


def test_mermaid_rendering_does_not_embed_external_script():
    html = docs_import.markdown_to_html(
        "# Diagram\n\n```mermaid\nflowchart LR\nA-->B\n```\n"
    )

    assert 'class="mermaid"' in html
    assert "<script" not in html.lower()


def test_image_dimension_attributes_are_added_for_real_images(tmp_path):
    from PIL import Image

    image = tmp_path / "example.png"
    Image.new("RGB", (640, 360), "white").save(image)

    assert docs_import.image_dimension_attributes(image) == ' width="640" height="360"'


def test_wikipedia_only_update_preserves_existing_media(monkeypatch, tmp_path):
    source = tmp_path / "sources" / "article"
    source.mkdir(parents=True)
    article = source / "article.md"
    article.write_text("# WordPress article\n", encoding="utf-8")
    (source / "meta.json").write_text(
        '{"slug":"wordpress-article","status":"publish","title":"WordPress article"}',
        encoding="utf-8",
    )
    original = '<section><img src="https://example.test/featured.jpg"></section><p>WordPress</p>'
    monkeypatch.setattr(
        docs_import,
        "existing_wp_doc",
        lambda *args, **kwargs: {"id": 42, "slug": "wordpress-article", "content": {"raw": original}},
    )
    updates = []
    monkeypatch.setattr(
        docs_import,
        "rest_request",
        lambda base, user, password, path, method="GET", payload=None: updates.append(payload) or payload,
    )

    result = docs_import.run_wikipedia_only_update(
        blog_sources_root=source.parent,
        dry_run=False,
        base_url="http://localhost/wordpress",
        user="test",
        password="secret",
        window_size=1,
    )

    assert result["results"][0]["action"] == "updated"
    assert result["results"][0]["links_added"] == 1
    assert "featured.jpg" in updates[0]["content"]
    assert "<p>WordPress</p>" not in updates[0]["content"]
    assert updates[0].keys() == {"content"}


def test_internal_links_preserve_query_and_fragment():
    html = docs_import.markdown_to_html(
        "[About](../about.md?view=full#team)\n",
        current_relative_path="pages/good.md",
        doc_lookup={"about.md": "about-page"},
        base_url="http://localhost/wordpress",
    )

    assert 'href="http://localhost/wordpress/about-page?view=full#team"' in html
    assert docs_import.resolve_markdown_link_target(
        "https://example.test/spec?view=full#section",
        doc_lookup={},
        base_url="http://localhost/wordpress",
    ) == "https://example.test/spec?view=full#section"


def test_local_document_links_upload_the_target(tmp_path, monkeypatch):
    document = tmp_path / "files" / "spec.pdf"
    document.parent.mkdir()
    document.write_bytes(b"%PDF-1.4 test")
    monkeypatch.setattr(
        docs_import,
        "upload_media_asset",
        lambda *args, **kwargs: "http://localhost/wordpress/wp-content/uploads/spec.pdf",
    )

    markdown = docs_import.rewrite_markdown_assets(
        "[Specification](../files/spec.pdf#page=2)\n",
        current_relative_path="pages/start.md",
        base_url="http://localhost/wordpress",
        user="test",
        password="secret",
        repo_root=tmp_path,
    )

    assert markdown == "[Specification](http://localhost/wordpress/wp-content/uploads/spec.pdf#page=2)\n"


def test_mixed_markdown_removes_comments_and_keeps_table():
    html = docs_import.markdown_to_html(
        load_fixture("mixed.md"),
        current_relative_path="pages/mixed.md",
        doc_lookup={"about.md": "about-page"},
        base_url="http://localhost/wordpress",
    )
    assert "<table>" in html
    assert "<ul>" in html
    assert "<!--" not in html
    assert "http://localhost/wordpress/about-page" in html


def test_table_edge_case_renders_without_crashing():
    html = docs_import.markdown_to_html(
        load_fixture("edge_table.md"),
        current_relative_path="pages/edge_table.md",
        doc_lookup={"about.md": "about-page"},
        base_url="http://localhost/wordpress",
    )
    assert "<table>" in html
    assert "<th" in html
    assert "<!--" not in html
    assert "http://localhost/wordpress/about-page" in html


def test_weird_markdown_does_not_crash_and_strips_comments():
    html = docs_import.markdown_to_html(
        load_fixture("weird.md"),
        current_relative_path="pages/weird.md",
        doc_lookup={"missing.md": "missing-page"},
        base_url="http://localhost/wordpress",
    )
    assert html.startswith("<div")
    assert "<!--" not in html
    assert "<ul>" in html or "<p>" in html


def test_poor_markdown_still_renders_and_is_safe():
    html = docs_import.markdown_to_html(
        load_fixture("poor.md"),
        current_relative_path="pages/poor.md",
        doc_lookup={},
        base_url="http://localhost/wordpress",
    )
    assert html.startswith("<div")
    assert "TODO" in html or "placeholder" in html or "draft" in html
    assert "<!--" not in html


def test_mermaid_fence_is_rendered_for_live_diagrams():
    html = docs_import.markdown_to_html(
        load_fixture("mermaid.md"),
        current_relative_path="pages/mermaid.md",
        doc_lookup={},
        base_url="http://localhost/wordpress",
    )
    assert '<pre class="mermaid"' in html
    assert "flowchart TD" in html
    assert "<script" not in html.lower()


def test_mermaid_block_renders_with_live_client_side_class():
    html = docs_import.markdown_to_html(
        "```mermaid\nflowchart TD\nA-->B\n```\n",
        current_relative_path="pages/mermaid_live.md",
        doc_lookup={},
        base_url="http://localhost/wordpress",
    )
    assert '<pre class="mermaid"' in html
    assert "<script" not in html.lower()


def test_build_blog_media_html_embeds_video_audio_and_document_players(monkeypatch, tmp_path):
    article_dir = tmp_path / "article"
    article_dir.mkdir()
    article_file = article_dir / "article.md"
    article_file.write_text("# Demo\n\nContent\n", encoding="utf-8")
    (article_dir / "video-demo.mp4").write_bytes(b"video")
    (article_dir / "audio-demo.mp3").write_bytes(b"audio")
    (article_dir / "spec-sheet.pdf").write_bytes(b"pdf")
    (article_dir / "diagram.svg").write_bytes(b'<svg xmlns="http://www.w3.org/2000/svg"></svg>')

    def fake_upload(base_url, user, password, local_path, title, alt_text):
        return {"id": 42, "url": f"https://example.test/{Path(local_path).name}"}

    monkeypatch.setattr(docs_import, "upload_media_asset_info", fake_upload)

    result = docs_import.build_blog_media_html(
        {"source_path": str(article_file)},
        "http://localhost/wordpress",
        "user",
        "pass",
        dry_run=False,
    )

    assert 'themisdb-import-video-player' in result["html"]
    assert 'themisdb-import-audio-player' in result["html"]
    assert 'themisdb-import-document' in result["html"]
    assert '<video' in result["html"]
    assert '<audio' in result["html"]
    assert '<a href="https://example.test/spec-sheet.pdf"' in result["html"]


def test_nested_lists_render_without_breaking():
    html = docs_import.markdown_to_html(
        load_fixture("nested_lists.md"),
        current_relative_path="pages/nested_lists.md",
        doc_lookup={"about.md": "about-page"},
        base_url="http://localhost/wordpress",
    )
    assert "<ol>" in html
    assert "First sub-item" in html
    assert "Paragraph after the list" in html
    assert "http://localhost/wordpress/about-page" in html


def test_malformed_links_do_not_crash_rendering():
    html = docs_import.markdown_to_html(
        load_fixture("malformed_links.md"),
        current_relative_path="pages/malformed_links.md",
        doc_lookup={"about.md": "about-page"},
        base_url="http://localhost/wordpress",
    )
    assert html.startswith("<div")
    assert "http://localhost/wordpress/about-page" in html
    assert "<!--" not in html


def test_html_embed_is_left_intact():
    html = docs_import.markdown_to_html(
        load_fixture("html_embed.md"),
        current_relative_path="pages/html_embed.md",
        doc_lookup={},
        base_url="http://localhost/wordpress",
    )
    assert "<div class=\"note\">" in html
    assert "<strong>Important:" in html
    assert "<blockquote>" in html


def test_target_block_contract_normalizes_core_blocks():
    blocks = docs_import.normalize_markdown_to_target_blocks(
        load_fixture("good.md"),
        current_relative_path="pages/good.md",
        doc_lookup={"about.md": "about-page"},
        base_url="http://localhost/wordpress",
    )
    types = [block["type"] for block in blocks]
    assert "heading" in types
    assert "paragraph" in types
    assert "list" in types
    assert "table" in types
    assert "code" in types
    assert "blockquote" in types
    assert docs_import.validate_target_blocks(blocks) == []


def test_callout_blocks_are_normalized_and_rendered():
    blocks = docs_import.normalize_markdown_to_target_blocks(
        load_fixture("callout.md"),
        current_relative_path="pages/callout.md",
        doc_lookup={},
        base_url="http://localhost/wordpress",
    )
    types = [block["type"] for block in blocks]
    assert "callout" in types
    assert docs_import.validate_target_blocks(blocks) == []
    html = docs_import.render_target_blocks_to_html(blocks, current_relative_path="pages/callout.md", base_url="http://localhost/wordpress")
    assert "callout-warning" in html or "callout" in html
    assert "destructive" in html


def test_markdown_standard_features_render_cleanly():
    html = docs_import.markdown_to_html(
        load_fixture("standards_check.md"),
        current_relative_path="pages/standards_check.md",
        doc_lookup={"about.md": "about-page"},
        base_url="http://localhost/wordpress",
    )
    assert "<h1>" not in html
    assert "<h2>Markdown Standards Check</h2>" in html
    assert "<h2>" in html
    assert "<table>" in html
    assert "<blockquote>" in html
    assert "<pre><code" in html
    assert "<input type=\"checkbox\"" in html
    assert "http://localhost/wordpress/about-page" in html
    assert "<!--" not in html


def test_markdown_advanced_standard_features_render_cleanly():
    html = docs_import.markdown_to_html(
        load_fixture("advanced_standard_check.md"),
        current_relative_path="pages/advanced_standard_check.md",
        doc_lookup={"about.md": "about-page"},
        base_url="http://localhost/wordpress",
    )
    assert "<h1>" not in html
    assert "<h2>Advanced Markdown Standards</h2>" in html
    assert "<h2>" in html
    assert "<table>" in html
    assert "<blockquote>" in html
    assert "<pre><code" in html
    assert "<div class=\"note\">" in html
    assert "<input type=\"checkbox\"" in html
    assert "http://localhost/wordpress/about-page" in html
    assert "<!--" not in html


def test_markdown_table_without_leading_pipes_renders_as_html_table():
    html = docs_import.markdown_to_html(
        "# Example\n\nName | Role\n--- | ---\nAlice | Admin\nBob | Editor\n",
        current_relative_path="pages/table.md",
        doc_lookup={},
        base_url="http://localhost/wordpress",
    )
    assert "<table>" in html
    assert "<th>" in html
    assert "<td>Alice</td>" in html
    assert "<td>Admin</td>" in html


def test_markdown_renderer_preserves_theme_compatible_lead_and_quote_classes():
    html = docs_import.markdown_to_html(
        "# Example\n\nThis is the cover paragraph.\n\n> This is a quote.\n",
        current_relative_path="pages/theme_compat.md",
        doc_lookup={},
        base_url="http://localhost/wordpress",
    )
    assert 'class="tv3-article-lead"' in html
    assert 'class="quote left kernthese"' in html
    assert "This is a quote." in html


def test_duplicate_leading_h1_is_removed_when_it_matches_title():
    html = '<div class="themisdb-formula-content"><h1>Example title</h1><p>Body text</p></div>'
    cleaned = docs_import.strip_duplicate_leading_h1(html, "Example title")
    assert "<h1>Example title</h1>" not in cleaned
    assert "Body text" in cleaned


def test_infer_tags_captures_security_and_compliance_keywords():
    tags = docs_manifest.infer_tags(Path("internal-planning-notes.md"), "# KRITIS-ready Datenplattform\n\nAir-Gap, Datensouveränität, lokale KI made in Germany\n")
    assert "security" in tags or "compliance" in tags
    assert "architecture" in tags or "governance" in tags


def test_infer_tags_captures_local_ai_and_ddil_family_terms():
    tags = docs_manifest.infer_tags(
        Path("mission-critical-airgap.md"),
        "# Local AI Operations\n\nDDIL operations require air-gapped deployment and sovereign data handling for mission critical workloads.\n",
    )
    assert "security" in tags or "support" in tags
    assert "architecture" in tags or "compliance" in tags


def test_classify_document_source_separates_public_and_developer_content():
    public_path = Path("source-links/docs/website/pages/themisdb.md")
    developer_path = Path("source-links/src/access_model/ROADMAP.md")
    feature_path = Path("source-links/src/FEATURES.md")
    internal_path = Path("source-links/docs/_standards/security-policy.md")

    assert docs_manifest.classify_document_source(public_path) == "public"
    assert docs_manifest.classify_document_source(developer_path) == "developer"
    assert docs_manifest.classify_document_source(feature_path) == "feature-teaser"
    assert docs_manifest.classify_document_source(internal_path) == "internal"

    public_pipeline = docs_manifest.build_source_pipeline(public_path)
    developer_pipeline = docs_manifest.build_source_pipeline(developer_path)
    feature_pipeline = docs_manifest.build_source_pipeline(feature_path)
    internal_pipeline = docs_manifest.build_source_pipeline(internal_path)

    assert public_pipeline["pipeline"] == "public-website"
    assert developer_pipeline["pipeline"] == "developer-docs"
    assert feature_pipeline["pipeline"] == "feature-teaser"
    assert internal_pipeline["pipeline"] == "internal-excluded"

    feature_tags = docs_manifest.infer_tags(feature_path, "# Features\n\nThe platform has a feature catalog for vector search, graph queries, and deployment workflows.\n")
    assert "feature" in feature_tags or "architecture" in feature_tags


def test_infer_document_module_groups_developer_docs_by_module():
    developer_path = Path("source-links/docs/api/authentication.md")
    website_path = Path("source-links/docs/website/pages/themisdb.md")
    security_path = Path("source-links/docs/security/krisis.md")

    assert docs_manifest.infer_document_module(developer_path) == "api"
    assert docs_manifest.infer_document_module(website_path) == "website"
    assert docs_manifest.infer_document_module(security_path) == "security"

    grouped = docs_manifest.group_documents_by_module({
        "documents": [
            {"source_path": str(developer_path), "relative_path": "api/authentication.md", "title": "Authentication", "module": "api"},
            {"source_path": str(website_path), "relative_path": "website/pages/themisdb.md", "title": "ThemisDB", "module": "website"},
            {"source_path": str(security_path), "relative_path": "security/krisis.md", "title": "KRITIS", "module": "security"},
        ]
    })
    assert set(grouped.keys()) == {"api", "website", "security"}


def test_frontmatter_round_trip_keeps_metadata_and_hash():
    sample = {
        "title": "Example document",
        "slug": "example-document",
        "category": "documentation",
        "status": "publish",
        "readiness": "ready",
        "score": 88,
        "author": "ThemisDB",
        "coauthors": ["Anthropic Claude", "GitHub Copilot"],
        "tags": ["documentation", "architecture"],
        "language": "en",
        "source_origin": "source-links/docs",
        "source_path": "source-links/docs/website/example-document.md",
        "hash": "abc123def456",
        "backlog": ["Validate public feed filters", "Check related-doc rewrite"],
    }
    block = docs_import.build_frontmatter_block(sample) if hasattr(docs_import, "build_frontmatter_block") else ""
    assert block.startswith("--- ")
    assert block.endswith(" ---\n")
    assert "hash: \"abc123def456\"" in block
    assert "coauthors: [\"Anthropic Claude\", \"GitHub Copilot\"]" in block

    parsed = docs_import.parse_frontmatter(block)
    assert parsed["title"] == "Example document"
    assert parsed["slug"] == "example-document"
    assert parsed["score"] == 88
    assert parsed["tags"] == ["documentation", "architecture"]
    assert parsed["coauthors"] == ["Anthropic Claude", "GitHub Copilot"]
    assert parsed["hash"] == "abc123def456"


def test_lesenswert_tag_is_preserved_in_frontmatter_and_normalization():
    frontmatter = "--- title: \"Lesenswert\"; slug: \"lesenswert\"; tag: lesenswert; category: documentation ---\n"
    parsed = docs_manifest.parse_frontmatter(frontmatter)
    assert parsed["tags"] == ["lesenswert"]
    assert docs_manifest.normalize_tags(["lesenswert", "recommended"]) == ["lesenswert", "recommended"]
    assert docs_manifest.normalize_tags("lesenswert") == ["lesenswert"]


def test_single_string_tags_are_supported_by_wordpress_term_normalization():
    assert docs_import.ensure_taxonomy_terms("lesenswert") == ["lesenswert"]
    assert docs_import.ensure_taxonomy_terms("research, support") == ["research", "support"]
    assert docs_import.primary_category_for_tags("lesenswert") == "lesenswert"


def test_research_tag_requires_doi_when_reviewed_and_published():
    reviewed_frontmatter = "--- title: \"Research paper\"; slug: \"research-paper\"; tag: research; status: publish; reviewed: true; review_status: peer-reviewed; doi: \"10.1234/example\"; category: documentation; hash: \"abc123\" ---\n"
    parsed = docs_manifest.parse_frontmatter(reviewed_frontmatter)
    assert parsed["tags"] == ["research"]
    assert parsed["doi"] == "10.1234/example"
    assert parsed["reviewed"] is True
    assert docs_manifest.validate_frontmatter_metadata(reviewed_frontmatter)["valid"] is True

    invalid_frontmatter = "--- title: \"Research paper\"; slug: \"research-paper\"; tag: research; status: publish; reviewed: true; review_status: peer-reviewed; category: documentation; hash: \"abc123\" ---\n"
    invalid_result = docs_manifest.validate_frontmatter_metadata(invalid_frontmatter)
    assert "missing_research_doi" in invalid_result["issues"]


def test_resolve_term_ids_skips_terms_the_user_cannot_create():
    original = docs_import.rest_request

    def fake_rest_request(base_url, user, password, path, method="GET", payload=None):
        if path == "wp-json/wp/v2/categories?search=architecture&per_page=20":
            return []
        if path == "wp-json/wp/v2/categories":
            raise RuntimeError("REST call failed: POST https://example.com/wp-json/wp/v2/categories -> 401: {\"code\":\"rest_cannot_create\"}")
        if path == "wp-json/wp/v2/categories?search=documentation&per_page=20":
            return [{"id": 42, "slug": "documentation"}]
        return []

    docs_import.rest_request = fake_rest_request
    try:
        assert docs_import.resolve_term_ids("https://example.com", "admin", "pw", "categories", ["documentation", "architecture"]) == [42]
    finally:
        docs_import.rest_request = original
