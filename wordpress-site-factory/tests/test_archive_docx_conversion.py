from __future__ import annotations

import importlib.util
from pathlib import Path

from docx import Document

CONVERTER_PATH = Path(__file__).resolve().parents[2] / "page-content-blog" / "convert_archiv_docx.py"
spec = importlib.util.spec_from_file_location("convert_archiv_docx", CONVERTER_PATH)
converter = importlib.util.module_from_spec(spec)
assert spec is not None and spec.loader is not None
spec.loader.exec_module(converter)


def test_docx_conversion_escapes_tables_and_avoids_slug_collisions(tmp_path):
    first = tmp_path / "first.docx"
    second = tmp_path / "second.docx"
    for path, body in ((first, "A | B"), (second, "Different body")):
        document = Document()
        document.add_heading("Same Title", level=1)
        table = document.add_table(rows=2, cols=2)
        table.cell(0, 0).text = "Key"
        table.cell(0, 1).text = "Value"
        table.cell(1, 0).text = body
        table.cell(1, 1).text = "C"
        document.save(path)

    first_result = converter.convert_docx_file(first, tmp_path)
    second_result = converter.convert_docx_file(second, tmp_path)

    assert first_result["output"] != second_result["output"]
    output = Path(first_result["output"]).read_text(encoding="utf-8")
    assert "A \\| B" in output
    assert first_result["table_rows"] == 3
    assert first_result["word_count"] > 0
