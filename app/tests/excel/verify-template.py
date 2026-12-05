import hashlib
import re
import sys
from pathlib import Path
from xml.etree import ElementTree as xml
from zipfile import ZipFile

MAIN = "http://schemas.openxmlformats.org/spreadsheetml/2006/main"
FORM = "xl/worksheets/sheet1.xml"
WORKBOOK = "xl/workbook.xml"
ORIGINAL_SHA256 = "b69cadc0d073e5e56bee6a2ef6daaf82138ced7468780f1269dec681dffee842"


def check(condition, reason):
    if not condition:
        raise SystemExit(reason)


def canonical(element):
    return (
        element.tag,
        sorted(element.attrib.items()),
        element.text if element.text and element.text.strip() else None,
        element.tail if element.tail and element.tail.strip() else None,
        [canonical(child) for child in element],
    )


def input_cells(root):
    result = {}
    for cell in root.findall(f"./{{{MAIN}}}sheetData/{{{MAIN}}}row/{{{MAIN}}}c"):
        match = re.fullmatch(r"[B-J]([0-9]+)", cell.attrib.get("r", ""))
        if match and 9 <= int(match[1]) <= 1003:
            result[cell.attrib["r"]] = cell
    return result


def compare_template(source_path, export_path):
    with source_path.open("rb") as stream:
        original_hash = hashlib.file_digest(stream, "sha256").hexdigest()
    check(original_hash == ORIGINAL_SHA256, "Original template hash mismatch.")
    with ZipFile(source_path) as original, ZipFile(export_path) as emitted:
        original_names = set(original.namelist())
        emitted_names = set(emitted.namelist())
        check(original_names == emitted_names, "Workbook component set changed.")
        check(len(emitted.namelist()) == len(emitted_names), "Duplicate ZIP components.")
        check(emitted.testzip() is None, "Emitted archive failed integrity check.")
        for name in original_names - {FORM, WORKBOOK}:
            check(original.read(name) == emitted.read(name), "Workbook component was unexpectedly changed.")

        before = xml.fromstring(original.read(WORKBOOK))
        after = xml.fromstring(emitted.read(WORKBOOK))
        calc = after.find(f"{{{MAIN}}}calcPr")
        if calc is not None and calc.get("fullCalcOnLoad") in {"1", "true"}:
            calc.attrib.pop("fullCalcOnLoad")
        check(canonical(before) == canonical(after), "Workbook structure changed.")

        before = xml.fromstring(original.read(FORM))
        after = xml.fromstring(emitted.read(FORM))
        source_cells = input_cells(before)
        output_cells = input_cells(after)
        check(len(source_cells) == 995 * 9 and source_cells.keys() == output_cells.keys(), "Input grid changed.")
        changed = set()
        for address, original_cell in source_cells.items():
            output_cell = output_cells[address]
            if canonical(original_cell) == canonical(output_cell):
                continue
            changed.add(address)
            check(output_cell.find(f"{{{MAIN}}}f") is None, "Input contains a formula.")
            check(
                output_cell.get("t") in ({"n", None} if address[0] in "HI" else {"inlineStr"}),
                "Emitted input has an invalid data type.",
            )
            attributes = dict(output_cell.attrib)
            attributes.pop("t", None)
            original_attributes = dict(original_cell.attrib)
            original_attributes.pop("t", None)
            check(attributes == original_attributes, "Emitted input changed cell attributes.")
            output_cell.attrib.clear()
            output_cell.attrib.update(original_cell.attrib)
            output_cell[:] = list(original_cell)
            output_cell.text = original_cell.text

        check(canonical(before) == canonical(after), "The report sheet changed outside its input grid.")
    print(f"Original preserved. Changed cells inside the input grid: {len(changed)}.")


if __name__ == "__main__":
    compare_template(Path(sys.argv[1]), Path(sys.argv[2]))
