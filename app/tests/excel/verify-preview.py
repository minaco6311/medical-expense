"""Validate the synthetic workbooks captured by tests/browser/excel-preview.mjs."""

import sys
from pathlib import Path
from xml.etree import ElementTree
from zipfile import ZipFile


NAMESPACES = {"s": "http://schemas.openxmlformats.org/spreadsheetml/2006/main"}
DEMO_ROWS = [
    ("本人", "眼科", "2026/01/15", 2500),
    ("家族A", "内科", "2026/02/08", 1800),
    ("家族A", "A薬局", "2026/02/08", 1200),
    ("家族B", "歯科", "2026/03/21", 3500),
    ("家族C", "皮膚科", "2026/04/12", 1600),
    ("家族C", "B薬局", "2026/04/12", 900),
    ("本人", "歯科", "2026/06/05", 4200),
    ("家族B", "眼科", "2026/08/18", 2800),
    ("家族A", "皮膚科", "2026/10/23", 2100),
    ("本人", "内科", "2026/12/03", 2400),
]


def workbook_rows(path):
    with ZipFile(path) as archive:
        sheet = ElementTree.fromstring(archive.read("xl/worksheets/sheet1.xml"))

    for row in sheet.findall("./s:sheetData/s:row", NAMESPACES):
        if not 9 <= int(row.get("r")) <= 1003:
            continue
        cells = {cell.get("r")[0]: cell for cell in row.findall("s:c", NAMESPACES)}

        def text(column):
            if column not in cells:
                return ""
            return cells[column].findtext("s:is/s:t", "", NAMESPACES)

        if not text("B"):
            continue
        assert all(cells[column].get("t") == "inlineStr" for column in "BC")
        yield (
            text("B"),
            text("C"),
            text("J"),
            int(cells["H"].findtext("s:v", namespaces=NAMESPACES)),
            int(cells["I"].findtext("s:v", namespaces=NAMESPACES)),
            tuple(column for column in "DEFG" if text(column) == "該当する"),
        )


def verify(path):
    _, _, _, year, mode = path.stem.split("-")
    if year == "2026":
        expected = [
            (name, provider, date, amount, 0, ("E" if provider.endswith("薬局") else "D",))
            for name, provider, date, amount in DEMO_ROWS
        ]
    elif year == "2025" and mode == "summary":
        expected = [("本人", "歯科", "", 9000, 0, ("D",))]
    elif year == "2025" and mode == "details":
        expected = [
            ("本人", "歯科", f"2025/03/{day}", amount, 0, ("D",))
            for day, amount in [("03", 2500), ("10", 3000), ("18", 3500)]
        ]
    else:
        raise ValueError(f"Unrecognized test workbook: {path.name}")

    rows = list(workbook_rows(path))
    if sorted(rows) != sorted(expected):
        raise AssertionError(f"Worksheet values differ from the expected fixture: {path.name}")
    paid = sum(row[3] for row in rows)
    applied = sum(row[4] for row in rows)
    if paid - applied != (23000 if year == "2026" else 9000):
        raise AssertionError(f"Worksheet total mismatch: {path.name}")
    print(f"PASS {path.name}: {len(rows)} rows, {paid} yen, {applied} yen compensation")


if __name__ == "__main__":
    for filename in sys.argv[1:]:
        verify(Path(filename))
