"""Checks every Foliosift fixture against dev/fixtures/MANIFEST.csv with independent readers.

Dev tool, never shipped. Shares no code with make-fixtures.py: it reads the manifest and the
files only, and judges each one with qpdf (through pikepdf 10.17.0) and with raw byte scans.

Run from the repository root:
    tools/.venv/Scripts/python.exe -I tools/fixtures/verify-fixtures.py [--bulk]

Prints one row per fixture and exits 1 if any check fails.
"""

import argparse
import csv
import hashlib
import io
import re
import sys
import zlib
from datetime import datetime, timezone
from pathlib import Path

import pikepdf
from pikepdf import Name

ROOT = Path(__file__).resolve().parents[2]
PDF_DIR = ROOT / "dev" / "fixtures" / "pdf"
MANIFEST = ROOT / "dev" / "fixtures" / "MANIFEST.csv"

COLUMNS = [
    "id", "file", "expected_scan_status", "expected_tagged", "expected_title",
    "expected_title_source", "expected_display_doc_title", "expected_lang",
    "expected_text_layer", "expected_likely_scanned", "expected_pages", "expected_has_forms",
    "expected_encrypted", "expected_pdfua_part", "expected_pdf_version", "notes",
]
HEAD = 1024
TAIL = 65536
MIB = 1024 * 1024
CAP = 20 * MIB
DECODE_LIMIT = 16 * MIB
NESTING_LIMIT = 1000
SAMPLE_PAGES = 5
LANG_PATTERN = re.compile(r"^[A-Za-z]{2,3}(-[A-Za-z0-9]{1,8})*$")
# The invented password make-fixtures.py gave F06; it protects only that test file.
F06_USER_PASSWORD = "example-user-pass"
TEXT_OPERATORS = {"Tj", "TJ", "'", '"'}


class Check:
    def __init__(self):
        self.failures = []
        self.notes = []

    def expect(self, condition, message):
        if not condition:
            self.failures.append(message)

    def same(self, label, expected, actual):
        if expected != actual:
            self.failures.append("{}: manifest {!r}, file {!r}".format(label, expected, actual))


def raw_facts(data):
    head = data[:HEAD]
    tail = data[-TAIL:] if len(data) > TAIL else data
    position = head.find(b"%PDF-")
    version = None
    if position >= 0:
        match = re.match(rb"%PDF-([0-9]\.[0-9])", head[position:])
        version = match.group(1).decode() if match else None
    encrypt = re.compile(rb"/Encrypt(?:\s+\d+\s+\d+\s+R|\s*<<)")
    return {
        "header_at": position,
        "version": version,
        "eof_tail": tail.count(b"%%EOF"),
        "eof_all": data.count(b"%%EOF"),
        "encrypt_raw": bool(encrypt.search(tail) or encrypt.search(head)),
        "linearized_raw": bool(re.search(rb"/Linearized\s+[0-9]", head)),
    }


def open_pdf(path, password="", inherit=True):
    try:
        return pikepdf.open(path, password=password, inherit_page_attributes=inherit), None
    except Exception as error:  # every qpdf failure is a fact to report, not a crash
        return None, error


def walk_pages(pdf):
    """Counts page leaves by walking /Kids with a visited set, so a loop cannot hang it."""
    leaves = []
    cycle = False
    stack = [pdf.Root.Pages]
    seen = set()
    while stack:
        node = stack.pop()
        key = node.objgen
        if key in seen:
            cycle = True
            continue
        seen.add(key)
        if node.get("/Type") == Name.Pages or "/Kids" in node:
            for kid in reversed(list(node.Kids)):
                stack.append(kid)
        else:
            leaves.append(node)
    return leaves, cycle


def resources(page_obj):
    node = page_obj
    while node is not None:
        if "/Resources" in node:
            return node.Resources
        node = node.get("/Parent")
    return pikepdf.Dictionary()


def page_text_chars(page_obj):
    """Non-whitespace bytes in the string operands of text-showing operators."""
    total = 0
    for operands, operator in pikepdf.parse_content_stream(page_obj):
        if str(operator) not in TEXT_OPERATORS:
            continue
        for operand in operands:
            items = operand if isinstance(operand, pikepdf.Array) else [operand]
            for item in items:
                if isinstance(item, pikepdf.String):
                    total += len(re.sub(rb"\s", b"", bytes(item)))
    return total


def page_images(page_obj):
    xobjects = resources(page_obj).get("/XObject", pikepdf.Dictionary())
    return sum(1 for value in xobjects.values() if value.get("/Subtype") == Name.Image)


def page_fonts(page_obj):
    return list(resources(page_obj).get("/Font", pikepdf.Dictionary()).keys())


def text_layer(chars):
    if not chars:
        return "none"
    full = sum(1 for count in chars if count >= 50)
    if full >= 0.8 * len(chars):
        return "full"
    return "partial" if any(chars) else "none"


def strip_tags_like_wordpress(text):
    # wp_strip_all_tags(): script and style elements go with their content, then every tag.
    text = re.sub(r"<(script|style)[^>]*?>.*?</\1>", "", text, flags=re.I | re.S)
    return re.sub(r"<[^>]*>", "", text).strip()


def xmp_value(pdf, key):
    try:
        meta = pdf.open_metadata()
    except Exception:
        return None
    value = meta.get(key)
    return str(value) if value not in (None, "") else None


def signals(pdf):
    root = pdf.Root
    struct = "/StructTreeRoot" in root
    mark = "/MarkInfo" in root and bool(root.MarkInfo.get("/Marked", False))
    tagged = "yes" if struct and mark else ("partial" if struct or mark else "no")
    info_title = None
    if "/Info" in pdf.trailer and "/Title" in pdf.trailer.Info:
        info_title = str(pdf.trailer.Info.Title)
    xmp_title = xmp_value(pdf, "dc:title")
    if info_title:
        title, source = strip_tags_like_wordpress(info_title), "info"
    elif xmp_title:
        title, source = xmp_title, "xmp"
    else:
        title, source = "none", "none"
    display = "no"
    if "/ViewerPreferences" in root and bool(root.ViewerPreferences.get("/DisplayDocTitle", False)):
        display = "yes"
    lang = "none"
    if "/Lang" in root:
        raw = str(root.Lang).strip()
        if LANG_PATTERN.match(raw) and len(raw) <= 35:
            lang = raw
    leaves, cycle = walk_pages(pdf)
    sample = leaves[:SAMPLE_PAGES]
    chars = [page_text_chars(page) for page in sample]
    layer = text_layer(chars)
    any_images = any(page_images(page) for page in leaves)
    forms = "no"
    if "/AcroForm" in root and len(root.AcroForm.get("/Fields", [])) > 0:
        forms = "yes"
    pdfua = xmp_value(pdf, "pdfuaid:part") or "none"
    return {
        "expected_tagged": tagged,
        "expected_title": title,
        "expected_title_source": source,
        "expected_display_doc_title": display,
        "expected_lang": lang,
        "expected_text_layer": layer,
        "expected_likely_scanned": "yes" if layer == "none" and any_images else "no",
        "expected_pages": str(len(leaves)),
        "expected_has_forms": forms,
        "expected_pdfua_part": pdfua,
        "_leaves": leaves,
        "_cycle": cycle,
        "_chars": chars,
    }


def inflated_length(raw):
    decompressor = zlib.decompressobj()
    total = 0
    nonzero = 0
    data = raw
    while data:
        out = decompressor.decompress(data, MIB)
        total += len(out)
        nonzero += len(out) - out.count(0)
        data = decompressor.unconsumed_tail
    rest = decompressor.flush()
    return total + len(rest), nonzero + len(rest) - rest.count(0)


def max_bracket_depth(data):
    depth = deepest = 0
    for byte in data:
        if byte == 0x5B:
            depth += 1
            deepest = max(deepest, depth)
        elif byte == 0x5D:
            depth -= 1
    return deepest, depth


def special_checks(fid, path, data, pdf, check, files):
    """Structure each fixture claims, beyond the manifest cells."""
    if fid == "F01" or fid in ("F17", "F19", "F22", "F28"):
        root = pdf.Root
        tree = root.StructTreeRoot
        check.expect(tree.get("/Type") == Name.StructTreeRoot, "StructTreeRoot /Type")
        document = tree.K
        check.expect(document.S == Name.Document, "structure root element is Document")
        leaves = walk_pages(pdf)[0]
        check.expect(len(document.K) == len(leaves), "one P element per page")
        for index, (element, page) in enumerate(zip(document.K, leaves)):
            check.expect(element.S == Name.P and element.Pg.objgen == page.objgen and int(element.K) == 0,
                         "P element {} points at its page with MCID 0".format(index))
            check.expect(int(page.StructParents) == index, "StructParents {}".format(index))
            check.expect(b"/P <</MCID 0>> BDC" in page.Contents.read_bytes(), "marked content on page {}".format(index))
        check.expect(len(tree.ParentTree.Nums) == 2 * len(leaves), "ParentTree has one entry per page")
        check.notes.append("struct tree: Document > {} P".format(len(document.K)))
    if fid == "F28":
        check.expect("/ViewerPreferences" in pdf.Root and "/DisplayDocTitle" not in pdf.Root.ViewerPreferences,
                     "ViewerPreferences present without DisplayDocTitle")
    if fid == "F04":
        for index, page in enumerate(walk_pages(pdf)[0]):
            check.expect(not page_fonts(page), "page {} has no /Font".format(index + 1))
            check.expect(page_images(page) == 1, "page {} has one image".format(index + 1))
            check.expect(page_text_chars(page) == 0, "page {} shows no text".format(index + 1))
        check.notes.append("no fonts, 1 image per page")
    if fid == "F05":
        leaves = walk_pages(pdf)[0]
        check.expect(page_text_chars(leaves[0]) >= 50, "page 1 has text")
        for page in leaves[1:]:
            check.expect(page_images(page) == 1 and page_text_chars(page) == 0, "pages 2-5 are images only")
    if fid == "F06":
        plain, error = open_pdf(path)
        check.expect(plain is None and isinstance(error, pikepdf.PasswordError), "refuses to open without the user password")
        check.expect(pdf.encryption.R == 6 and str(pdf.encryption.stream_method).endswith("aesv3"), "AES-256, R6")
        check.notes.append("needs user password; R{} {}".format(pdf.encryption.R, pdf.encryption.stream_method))
    if fid == "F07":
        check.expect(pdf.is_encrypted and pdf.user_password_matched and not pdf.owner_password_matched,
                     "opens with the empty user password only")
        check.expect(pdf.encryption.R == 6, "R6")
        check.notes.append("opens without a password; R{}".format(pdf.encryption.R))
    if fid == "F08":
        f02 = files["F02"].read_bytes()
        check.expect(data == f02[: int(len(f02) * 0.6)], "exactly the first 60% of F02's bytes")
        check.notes.append("{} of {} bytes of F02".format(len(data), len(f02)))
    if fid == "F09":
        check.expect(data.startswith(b"<!DOCTYPE html>"), "starts as an HTML page")
    if fid == "F10":
        check.expect(data.startswith(b"%PDF-1.7\n") and len(data) == 9 + 4096, "header plus 4,096 bytes")
    if fid == "F11":
        leaves = walk_pages(pdf)[0]
        check.expect(len(leaves) == 400, "400 pages")
        check.expect(55 * MIB <= len(data) <= 65 * MIB, "about 60 MB")
        check.expect(all(page_images(page) == 1 for page in leaves), "one image per page")
        check.notes.append("{} pages, {:.1f} MiB".format(len(leaves), len(data) / MIB))
    if fid == "F14":
        fonts = resources(walk_pages(pdf)[0][0]).Font
        descendants = [font.DescendantFonts[0] for font in fonts.values() if "/DescendantFonts" in font]
        check.expect(any(str(font.BaseFont) == "/STSong-Light" and font.Subtype == Name.CIDFontType0 for font in descendants),
                     "uses the STSong-Light CID font")
        check.notes.append("CID font STSong-Light")
    if fid == "F15":
        fonts = resources(walk_pages(pdf)[0][0]).Font
        maps = [font.ToUnicode.read_bytes() for font in fonts.values() if "/ToUnicode" in font]
        arabic = any(re.search(rb"<06[0-9A-Fa-f]{2}>", cmap) for cmap in maps)
        embedded = [font for font in fonts.values() if font.get("/Subtype") == Name.TrueType and "/FontFile2" in font.FontDescriptor]
        check.expect(bool(embedded) and arabic, "embedded TrueType font with Arabic code points in ToUnicode")
        check.notes.append("embedded {}".format(", ".join(str(font.BaseFont) for font in embedded)))
    if fid == "F16":
        check.expect("/Title" not in pdf.trailer.Info, "no Info Title")
    if fid == "F17":
        check.expect(xmp_value(pdf, "pdfuaid:part") == "1", "XMP pdfuaid:part 1")
    if fid == "F18":
        fields = pdf.Root.AcroForm.Fields
        check.expect(len(fields) == 2 and all(field.FT == Name.Tx for field in fields), "two text fields")
        check.notes.append("fields: " + ", ".join(str(field.T) for field in fields))
    if fid == "F19":
        entry = pdf.get_xref_table()[pdf.Root.objgen]
        check.expect(entry.type == 2, "catalog stored in an object stream")
        check.expect(b"trailer" not in data and b"/XRef" in data, "cross-reference stream, no trailer keyword")
        check.notes.append("catalog {} in object stream {}".format(pdf.Root.objgen[0], entry.obj_stream_number))
    if fid == "F20":
        f02 = files["F02"].read_bytes()
        check.expect(data.startswith(f02) and len(data) > len(f02), "F02's bytes plus an appended update")
        check.expect(data.count(b"%%EOF") == 2, "two %%EOF markers")
        last_trailer = data[data.rindex(b"trailer"):]
        check.expect(b"/Prev" in last_trailer, "the last trailer has /Prev")
        first, _ = open_pdf(io.BytesIO(f02))
        check.expect(first is not None and "/Title" not in first.trailer.Info, "the first revision has no Title")
        check.notes.append("update of {} bytes".format(len(data) - len(f02)))
    if fid == "F21":
        check.expect(pdf.pdf_version == "2.0", "qpdf reads version 2.0")
    if fid == "F22":
        check.expect(pdf.is_linearized and pdf.check_linearization(stream=io.StringIO()), "linearized and qpdf's check passes")
    if fid == "F23":
        info = pdf.trailer.Info
        check.expect(str(info.Title) == "<script>alert(1)</script>Agenda", "raw hostile Title")
        check.expect(str(info.Producer) == '=HYPERLINK("http://example.invalid","x")', "raw hostile Producer")
        check.expect(str(pdf.Root.Lang) == '"><img src=x onerror=alert(1)>', "raw hostile Lang")
    if fid == "F24":
        stream = walk_pages(pdf)[0][0].Contents
        check.expect(stream.Filter == Name.FlateDecode, "FlateDecode content stream")
        total, nonzero = inflated_length(stream.read_raw_bytes())
        check.expect(total == 1024 * MIB and nonzero == 0, "inflates to 1 GiB of zeros")
        check.expect(total > DECODE_LIMIT, "over the 16 MB decode limit")
        check.notes.append("{:,} compressed -> {:,} inflated bytes".format(len(stream.read_raw_bytes()), total))
    if fid == "F25":
        start = data.index(b"7 0 obj")
        body = data[start:data.index(b"endobj", start)]
        deepest, balance = max_bracket_depth(body)
        check.expect(deepest == 5000 and balance == 0, "array nested 5,000 deep and balanced")
        check.expect(b"/FoliosiftNested 7 0 R" in data, "referenced from the catalog")
        check.notes.append("max depth {} (limit {})".format(deepest, NESTING_LIMIT))
    if fid == "F26":
        _, cycle = walk_pages(pdf)
        check.expect(cycle, "the page tree has a loop")
        check.notes.append("cycle found in /Kids")
    if fid == "F27":
        check.expect(len(data) == 0, "empty")
    if fid == "F29":
        check.expect(data.startswith(b"<?php"), "starts with <?php")
    if fid == "F30":
        start = data.index(b"6 0 obj\n") + len(b"6 0 obj\n")
        run = re.match(rb"(?:%\n)+", data[start:])
        lines = len(run.group(0)) // 2 if run else 0
        check.expect(lines >= 1_000_000, "a very long run of consecutive comment lines")
        check.expect(str(pdf.trailer.Info.Title) == "Example County Comment Test", "qpdf reads the Info object after the comments")
        check.expect(len(data) < CAP, "under the 20 MB cap, so the analyser parses it")
        check.notes.append("{:,} comment lines".format(lines))


def verify_row(row, files):
    check = Check()
    fid = row["id"]
    path = PDF_DIR / row["file"]
    if not path.is_file():
        check.failures.append("file missing")
        return check, {}
    data = path.read_bytes()
    facts = raw_facts(data)
    facts["bytes"] = len(data)
    facts["sha1"] = hashlib.sha1(data).hexdigest()
    facts["mtime"] = datetime.fromtimestamp(path.stat().st_mtime, tz=timezone.utc)
    check.expect(2012 <= facts["mtime"].year <= 2028, "mtime inside 2012-2028")

    if row["expected_pdf_version"]:
        check.same("pdf_version", row["expected_pdf_version"], facts["version"])

    status = row["expected_scan_status"]
    if status == "not_pdf":
        check.expect(facts["header_at"] < 0, "no %PDF- in the first 1,024 bytes")
        return check, facts

    password = F06_USER_PASSWORD if fid == "F06" else ""
    pdf, error = open_pdf(path, password)
    if pdf is None and "Loop detected" in str(error):
        # qpdf's own page walk refuses a looping tree; open without it and walk by hand.
        check.notes.append("qpdf: " + str(error).split(": ", 1)[-1])
        pdf, error = open_pdf(path, password, inherit=False)
    facts["opened"] = pdf is not None
    facts["warnings"] = len(pdf.get_warnings()) if pdf is not None else None
    if pdf is not None:
        facts["encrypted"] = pdf.is_encrypted
        facts["linearized"] = pdf.is_linearized
    if row["expected_encrypted"]:
        actual = "yes" if (pdf is not None and pdf.is_encrypted) or facts["encrypt_raw"] else "no"
        check.same("encrypted", row["expected_encrypted"], actual)

    if status == "encrypted":
        check.expect(pdf is not None and pdf.is_encrypted and facts["encrypt_raw"], "encrypted, /Encrypt in the trailer")
    elif status == "too_large":
        check.expect(len(data) > CAP, "larger than the 20 MB cap")
    elif status == "corrupt":
        reasons = []
        if facts["eof_all"] == 0:
            reasons.append("no %%EOF")
        if pdf is None:
            reasons.append("qpdf cannot open it ({})".format(type(error).__name__))
        elif facts["warnings"]:
            reasons.append("qpdf repaired it with {} warnings".format(facts["warnings"]))
        if fid == "F24":
            reasons.append("stream over the decode limit")
        if fid == "F25":
            reasons.append("nesting over the limit")
        if fid == "F30":
            run = longest = 0
            for line in data.splitlines():
                run = run + 1 if line.startswith(b"%") else 0
                longest = max(longest, run)
            if longest > 10000:
                reasons.append("{:,} consecutive comment lines".format(longest))
        check.expect(bool(reasons), "a reason to be corrupt")
        check.notes.append("; ".join(reasons))
    elif status == "analysed":
        check.expect(pdf is not None, "qpdf opens it")
        check.expect(len(data) <= CAP, "under the 20 MB cap")
        check.expect(not facts["encrypt_raw"], "not encrypted")

    asserted = [column for column in COLUMNS[3:-2] if row[column] and column != "expected_encrypted"]
    if asserted and pdf is not None:
        found = signals(pdf)
        facts["pages"] = found["expected_pages"]
        for column in asserted:
            check.same(column.replace("expected_", ""), row[column], found[column])
        if fid in ("F14", "F15"):
            check.notes.append("text bytes per page {}".format(found["_chars"]))
    elif asserted:
        check.failures.append("signals asserted but qpdf cannot open the file")
    if pdf is not None:
        facts.setdefault("pages", str(len(walk_pages(pdf)[0])) if fid != "F26" else "loop")
        try:
            special_checks(fid, path, data, pdf, check, files)
        except Exception as problem:
            check.failures.append("structure check raised {}: {}".format(type(problem).__name__, problem))
    elif fid in ("F10",):
        special_checks(fid, path, data, pdf, check, files)
    return check, facts


def verify_large_extras():
    rows = []
    large = PDF_DIR / "large"
    for size in (1, 5, 10, 20, 40, 80):
        for kind in ("text", "image"):
            path = large / "ladder-{}mb-{}.pdf".format(size, kind)
            check = Check()
            if not path.is_file():
                check.failures.append("missing")
                rows.append((path.name, check, {}))
                continue
            data = path.read_bytes()
            facts = raw_facts(data)
            facts["bytes"] = len(data)
            facts["sha1"] = hashlib.sha1(data).hexdigest()
            check.expect(0.9 * size * MIB <= len(data) <= size * MIB, "within 90-100% of {} MiB".format(size))
            check.expect(facts["eof_tail"] == 1 and facts["version"] == "1.4", "header 1.4 and one %%EOF")
            pdf, error = open_pdf(path)
            check.expect(pdf is not None and not pdf.get_warnings(), "qpdf opens it cleanly")
            if pdf is not None:
                leaves, _ = walk_pages(pdf)
                facts["pages"] = str(len(leaves))
                if kind == "image":
                    check.expect(all(page_images(page) == 1 for page in leaves), "one image per page")
                else:
                    check.expect(page_text_chars(leaves[0]) > 10000, "dense text on page 1")
            mtime = datetime.fromtimestamp(path.stat().st_mtime, tz=timezone.utc)
            check.expect(2012 <= mtime.year <= 2028, "mtime inside 2012-2028")
            rows.append(("large/" + path.name, check, facts))
    return rows


def verify_bulk(deep):
    folder = PDF_DIR / "bulk"
    files = sorted(folder.glob("*.pdf")) if folder.is_dir() else []
    check = Check()
    if not files:
        return None
    sizes = [path.stat().st_size for path in files]
    years = [datetime.fromtimestamp(path.stat().st_mtime, tz=timezone.utc).year for path in files]
    kinds = {}
    for path in files:
        kind = path.stem.split("-")[-1]
        kinds[kind] = kinds.get(kind, 0) + 1
    check.expect(min(sizes) >= 20 * 1024 and max(sizes) <= 60 * 1024, "every file 20-60 KB")
    check.expect(min(years) >= 2012 and max(years) <= 2028, "mtimes inside 2012-2028")
    check.expect(set(kinds) == {"tagged", "untagged", "scanned", "spanish", "form"}, "five kinds")
    titles = set()
    if deep:
        for path in files:
            pdf, error = open_pdf(path)
            if pdf is None:
                check.failures.append("{}: {}".format(path.name, error))
                continue
            if "/Title" in pdf.trailer.Info:
                titles.add(str(pdf.trailer.Info.Title))
            pdf.close()
    summary = "{} files, {:,}-{:,} bytes, years {}-{}, kinds {}".format(
        len(files), min(sizes), max(sizes), min(years), max(years),
        ", ".join("{} {}".format(k, v) for k, v in sorted(kinds.items())))
    if deep:
        summary += ", all opened by qpdf, {} distinct titles".format(len(titles))
    return summary, check


def main():
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--bulk", action="store_true", help="also open every bulk file with qpdf")
    parser.add_argument("--small-only", action="store_true", help="skip the ladder and bulk checks")
    args = parser.parse_args()

    with MANIFEST.open(encoding="utf-8", newline="") as handle:
        reader = csv.DictReader(handle)
        header = reader.fieldnames
        rows = list(reader)
    failed = 0
    if header != COLUMNS:
        print("MANIFEST columns differ from docs/05 section 2.3: {}".format(header))
        failed += 1
    ids = [row["id"] for row in rows]
    expected_ids = ["F{:02d}".format(n) for n in range(31)]
    if ids != expected_ids:
        print("MANIFEST ids are not exactly F00-F30 in order: {}".format(ids))
        failed += 1
    files = {row["id"]: PDF_DIR / row["file"] for row in rows}

    line = "{:<4} {:<28} {:>11} {:<12} {:<4} {:<7} {:<4} {:<4} {:<6} {:<4}  {}"
    print(line.format("id", "file", "bytes", "sha1", "ver", "eof t/a", "enc", "lin", "pages", "year", "result"))
    for row in rows:
        check, facts = verify_row(row, files)
        result = "PASS" if not check.failures else "FAIL: " + "; ".join(check.failures)
        if check.notes and not check.failures:
            result += " (" + "; ".join(check.notes) + ")"
        failed += 1 if check.failures else 0
        print(line.format(
            row["id"], row["file"][:28], "{:,}".format(facts.get("bytes", 0)), facts.get("sha1", "")[:12],
            facts.get("version") or "-", "{}/{}".format(facts.get("eof_tail", "-"), facts.get("eof_all", "-")),
            "yes" if facts.get("encrypted") or facts.get("encrypt_raw") else "no",
            "yes" if facts.get("linearized") or facts.get("linearized_raw") else "no",
            facts.get("pages", "-"), facts["mtime"].year if "mtime" in facts else "-", result))

    if not args.small_only:
        for name, check, facts in verify_large_extras():
            result = "PASS" if not check.failures else "FAIL: " + "; ".join(check.failures)
            failed += 1 if check.failures else 0
            print(line.format("L", name[:28], "{:,}".format(facts.get("bytes", 0)), facts.get("sha1", "")[:12],
                              facts.get("version") or "-", "{}/{}".format(facts.get("eof_tail", "-"), facts.get("eof_all", "-")),
                              "no", "no", facts.get("pages", "-"), "", result))
        bulk = verify_bulk(args.bulk)
        if bulk:
            summary, check = bulk
            failed += 1 if check.failures else 0
            print("bulk: " + summary + (" PASS" if not check.failures else " FAIL: " + "; ".join(check.failures)))
        else:
            print("bulk: not generated")

    print("{} failed".format(failed) if failed else "all checks passed")
    return 1 if failed else 0


if __name__ == "__main__":
    sys.exit(main())
