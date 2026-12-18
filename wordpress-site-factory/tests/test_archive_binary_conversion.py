from __future__ import annotations

import importlib.util
import zipfile
from pathlib import Path

CONVERTER_PATH = Path(__file__).resolve().parents[2] / "page-content-blog" / "convert_archiv_binary.py"
spec = importlib.util.spec_from_file_location("convert_archiv_binary", CONVERTER_PATH)
converter = importlib.util.module_from_spec(spec)
assert spec is not None and spec.loader is not None
spec.loader.exec_module(converter)


def test_pptx_text_is_extracted_in_slide_order(tmp_path):
    source = tmp_path / "deck.pptx"
    slide_2 = b'<p:sld xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><a:t>Second</a:t></p:sld>'
    slide_1 = b'<p:sld xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><a:t>First</a:t></p:sld>'
    with zipfile.ZipFile(source, "w") as archive:
        archive.writestr("ppt/slides/slide2.xml", slide_2)
        archive.writestr("ppt/slides/slide1.xml", slide_1)

    result = converter.convert_file(source, tmp_path)
    markdown = Path(result["output"]).read_text(encoding="utf-8")

    assert markdown.index("First") < markdown.index("Second")
    assert result["slides"] == 2
    assert result["word_count"] > 0
