"""Generates the Foliosift PDF fixture set and its oracle, dev/fixtures/MANIFEST.csv.

Dev tool, never shipped. Every file is produced here, so its content and expected signals are
known in advance; every title, name and line of text is invented.

Run from the repository root (the virtual environment of tools/setup-dev.sh holds pikepdf 10.17.0, reportlab 5.1.0 and
Pillow 13.0.0):
    tools/.venv/Scripts/python.exe -I tools/fixtures/make-fixtures.py
    tools/.venv/Scripts/python.exe -I tools/fixtures/make-fixtures.py --set small
    tools/.venv/Scripts/python.exe -I tools/fixtures/make-fixtures.py --set none --bulk 5000

Writes:
    dev/fixtures/pdf/*.pdf             F00-F10, F12-F30 (small)
    dev/fixtures/pdf/large/*.pdf       F11 and the size ladder
    dev/fixtures/pdf/bulk/*.pdf        only with --bulk N
    dev/fixtures/MANIFEST.csv          whenever the small set is written

Manifest cells: empty = not asserted; "none" = asserted absent (NULL); yes/no; tagged
yes/partial/no; text layer full/partial/none.

The script runs with python -I (isolated mode), which leaves its own folder off sys.path, so it
imports nothing from beside it. tools/fixtures/verify-fixtures.py checks the output with
independent readers.
"""

import argparse
import csv
import io
import math
import os
import random
import re
import sys
import time
import zlib
from datetime import datetime, timedelta, timezone
from pathlib import Path

import pikepdf
from pikepdf import Array, Dictionary, Encryption, Name, ObjectStreamMode, String
from PIL import Image, ImageDraw, ImageFont
from reportlab.lib.pagesizes import A4, LETTER, TABLOID
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.cidfonts import UnicodeCIDFont
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.pdfgen import canvas

ROOT = Path(__file__).resolve().parents[2]
DEFAULT_OUT = ROOT / "dev" / "fixtures" / "pdf"
MANIFEST = ROOT / "dev" / "fixtures" / "MANIFEST.csv"

SEED = 20261025
MIB = 1024 * 1024

# Invented passwords for the two encrypted fixtures; they protect nothing but test files.
F06_USER_PASSWORD = "example-user-pass"
F06_OWNER_PASSWORD = "example-owner-pass"
F07_OWNER_PASSWORD = "example-owner-only"

# F30: consecutive "%" comment lines before the Info dictionary. smalot 2.13.1 skips each comment
# with one recursive getRawObject() call and does not count it against the nesting limit; this
# many lines stop a PHP worker at memory_limit 128M, 256M and 512M (measured). Two bytes per line keep the file under the 20 MB default analysis cap.
F30_COMMENT_LINES = 2_000_000

F24_INFLATED_BYTES = 1024 * MIB
F25_DEPTH = 5000

MANIFEST_COLUMNS = [
    "id", "file", "expected_scan_status", "expected_tagged", "expected_title",
    "expected_title_source", "expected_display_doc_title", "expected_lang",
    "expected_text_layer", "expected_likely_scanned", "expected_pages", "expected_has_forms",
    "expected_encrypted", "expected_pdfua_part", "expected_pdf_version", "notes",
]

WORDS = (
    "agenda board budget clerk committee community county district drainage election facility "
    "hearing housing library licence meeting minutes motion notice office ordinance parks permit "
    "planning policy public record report resident review road safety schedule service session "
    "staff summary transit treasurer water zoning bridge archive calendar grant inspection"
).split()
SYLLABLES = "ba be bi bo bu da de di do du ka ke ki ko ku la le li lo lu ma me mi mo mu na ne ni no nu ra re ri ro ru sa se si so su ta te ti to tu va ve vi vo vu".split()
PLACES = ["County", "Township", "Valley District", "Harbor City", "River Authority", "Lakeside Borough"]
BODIES = ["Board", "Parks Committee", "Planning Commission", "Water Board", "Library Trust", "Transit Office"]
DOC_TYPES = ["Agenda", "Minutes", "Annual Report", "Public Notice", "Budget Summary", "Permit Guide"]

SPANISH_LINES = [
    "Orden del día de la Junta del Condado de Ejemplo.",
    "Reunión pública ordinaria: participación ciudadana y señalización de vías.",
    "Punto 1: aprobación del acta de la sesión anterior, con correcciones menores.",
    "Punto 2: presupuesto anual del área de parques, bibliotecas y caminos rurales.",
    "Punto 3: informe de la oficina técnica sobre licencias de construcción.",
    "Punto 4: ruegos y preguntas de los vecinos; turno de réplica del secretario.",
    "Las sesiones se celebran en el salón principal; acceso sin escalones.",
]
CHINESE_LINES = [
    "示例县委员会会议议程",
    "第一项：审议上次会议记录。",
    "第二项：公园、图书馆和道路年度预算。",
    "第三项：建筑许可证办公室报告。",
    "第四项：居民提问与答复。",
]
ARABIC_LINES = [
    "جدول أعمال مجلس المقاطعة النموذجية",
    "البند الأول: مراجعة محضر الجلسة السابقة",
    "البند الثاني: الميزانية السنوية للحدائق والمكتبات والطرق",
    "البند الثالث: تقرير مكتب التراخيص",
    "البند الرابع: أسئلة السكان والردود عليها",
]
ARABIC_FONT_CANDIDATES = ["arial.ttf", "tahoma.ttf", "segoeui.ttf", "times.ttf"]


def log(message):
    print(message, flush=True)


# ---------------------------------------------------------------------------------------------
# Text and dates
# ---------------------------------------------------------------------------------------------

def sentence(rng, low=8, high=12):
    words = [rng.choice(WORDS) for _ in range(rng.randint(low, high))]
    return (" ".join(words)).capitalize() + "."


def invented_word(rng):
    return "".join(rng.choice(SYLLABLES) for _ in range(rng.randint(2, 4)))


def dense_line(rng, chars):
    parts = []
    length = 0
    while length < chars:
        word = invented_word(rng)
        parts.append(word)
        length += len(word) + 1
    return " ".join(parts)


def invented_title(rng):
    return "Example {} {} {} {}".format(
        rng.choice(PLACES), rng.choice(BODIES), rng.choice(DOC_TYPES), rng.randint(2012, 2028)
    )


def pdf_date(when):
    return when.strftime("D:%Y%m%d%H%M%S+00'00'")


def spread_dates(count, start_year=2012, end_year=2028):
    start = datetime(start_year, 1, 15, 9, 30, tzinfo=timezone.utc)
    end = datetime(end_year, 12, 10, 16, 0, tzinfo=timezone.utc)
    if count <= 1:
        return [start]
    step = (end - start) / (count - 1)
    return [start + step * i for i in range(count)]


def set_mtime(path, when):
    stamp = when.timestamp()
    os.utime(path, (stamp, stamp))


# ---------------------------------------------------------------------------------------------
# Building blocks
# ---------------------------------------------------------------------------------------------

def reportlab_pages(pages, font="Helvetica", size=11, pagesize=LETTER, lang=None, fields=None):
    """Returns PDF bytes with one page per list of lines, drawn with reportlab."""
    buf = io.BytesIO()
    pdf = canvas.Canvas(buf, pagesize=pagesize, invariant=1, pageCompression=1)
    width, height = pagesize
    leading = size * 1.35
    for index, lines in enumerate(pages):
        text = pdf.beginText(54, height - 72)
        text.setFont(font, size)
        text.setLeading(leading)
        text.textLines(lines)
        pdf.drawText(text)
        if fields and index == 0:
            for number, (name, tooltip) in enumerate(fields):
                pdf.setFont("Helvetica", 10)
                pdf.drawString(54, 300 - number * 50 + 26, tooltip)
                pdf.acroForm.textfield(
                    name=name, tooltip=tooltip, x=54, y=300 - number * 50, width=240, height=22,
                    borderStyle="inset", forceBorder=True,
                )
        pdf.showPage()
    pdf.save()
    return buf.getvalue()


def text_page_lines(rng, title, page_number, page_count, lines=24):
    out = [title, "Page {} of {}".format(page_number, page_count), ""]
    out += [sentence(rng) for _ in range(lines)]
    return out


def open_bytes(data):
    return pikepdf.open(io.BytesIO(data))


def replace_info(pdf, when, title=None, producer="Foliosift fixture generator", extra=None):
    """Replaces reportlab's default Info keys (Title "untitled", Author "anonymous", ...)."""
    info = Dictionary(
        Producer=String(producer),
        Creator=String("make-fixtures.py"),
        CreationDate=String(pdf_date(when)),
        ModDate=String(pdf_date(when)),
    )
    if title is not None:
        info.Title = String(title)
    for key, value in (extra or {}).items():
        info[key] = value
    pdf.trailer.Info = pdf.make_indirect(info)


def add_struct_tree(pdf):
    """A minimal but real structure tree: Document > one P per page, content in marked content."""
    root = pdf.make_indirect(Dictionary(Type=Name.StructTreeRoot))
    document = pdf.make_indirect(Dictionary(Type=Name.StructElem, S=Name.Document, P=root, K=Array()))
    nums = Array()
    for index, page in enumerate(pdf.pages):
        page.contents_coalesce()
        content = page.obj.Contents.read_bytes()
        page.obj.Contents = pdf.make_stream(b"/P <</MCID 0>> BDC\n" + content + b"\nEMC\n")
        page.obj.StructParents = index
        paragraph = pdf.make_indirect(
            Dictionary(Type=Name.StructElem, S=Name.P, P=document, Pg=page.obj, K=0)
        )
        document.K.append(paragraph)
        nums.append(index)
        nums.append(Array([paragraph]))
    root.K = document
    root.ParentTree = pdf.make_indirect(Dictionary(Nums=nums))
    root.ParentTreeNextKey = len(pdf.pages)
    pdf.Root.StructTreeRoot = root


def set_xmp(pdf, values):
    with pdf.open_metadata(set_pikepdf_as_editor=False, update_docinfo=False) as meta:
        for key, value in values.items():
            meta[key] = value


def save(pdf, path, version, **options):
    path.parent.mkdir(parents=True, exist_ok=True)
    if "encryption" not in options:
        options.setdefault("deterministic_id", True)
    if version:
        options.setdefault("force_version", version)
    pdf.save(path, **options)


def load_ui_font(size):
    for name in ("arial.ttf", "tahoma.ttf", "segoeui.ttf"):
        candidate = Path("C:/Windows/Fonts") / name
        if candidate.is_file():
            return ImageFont.truetype(str(candidate), size)
    return ImageFont.load_default(size=size)


def text_image_jpeg(lines, width=1275, height=1650, quality=70):
    """A grayscale page image with text drawn into its pixels: what a scanner produces."""
    image = Image.new("L", (width, height), 250)
    draw = ImageDraw.Draw(image)
    font = load_ui_font(30)
    y = 130
    for line in lines:
        draw.text((110, y), line, fill=20, font=font)
        y += 52
    buf = io.BytesIO()
    image.save(buf, "JPEG", quality=quality)
    return buf.getvalue(), width, height


def noise_jpeg(rng, side, quality=75):
    image = Image.frombytes("L", (side, side), rng.randbytes(side * side))
    buf = io.BytesIO()
    image.save(buf, "JPEG", quality=quality)
    return buf.getvalue(), side, side


def noise_side_for(target_bytes, rng):
    """Side of a square noise JPEG close to target_bytes (JPEG of noise is about 0.57 B/px)."""
    side = max(64, int(math.sqrt(target_bytes / 0.57)))
    for _ in range(3):
        data, _, _ = noise_jpeg(rng, side)
        side = max(64, int(side * math.sqrt(target_bytes / len(data))))
    return side


def add_image_page(pdf, jpeg, px_width, px_height, page_size=(612, 792)):
    image = pikepdf.Stream(pdf, jpeg)
    image.Type = Name.XObject
    image.Subtype = Name.Image
    image.Width = px_width
    image.Height = px_height
    image.ColorSpace = Name.DeviceGray
    image.BitsPerComponent = 8
    image.Filter = Name.DCTDecode
    page = pdf.add_blank_page(page_size=page_size)
    page.obj.Resources = Dictionary(XObject=Dictionary(Im0=image))
    page.obj.Contents = pdf.make_stream(b"q %d 0 0 %d 0 0 cm /Im0 Do Q" % page_size)
    return page


def pdf_string(text):
    escaped = text.replace("\\", "\\\\").replace("(", "\\(").replace(")", "\\)")
    return b"(" + escaped.encode("latin-1") + b")"


class RawPdf:
    """Writes PDF bytes by hand, for fixtures no well-behaved library would produce."""

    def __init__(self, version="1.4"):
        self.version = version
        self.objects = {}

    def add(self, number, body):
        self.objects[number] = body

    def add_stream(self, number, entries, data):
        self.objects[number] = (
            b"<< " + entries + b" /Length " + str(len(data)).encode() + b" >>\nstream\n"
            + data + b"\nendstream"
        )

    def build(self, root, info):
        out = bytearray(b"%PDF-" + self.version.encode() + b"\n%\xe2\xe3\xcf\xd3\n")
        offsets = {}
        for number in sorted(self.objects):
            offsets[number] = len(out)
            out += str(number).encode() + b" 0 obj\n" + self.objects[number] + b"\nendobj\n"
        size = max(self.objects) + 1
        xref_at = len(out)
        out += b"xref\n0 " + str(size).encode() + b"\n0000000000 65535 f \n"
        for number in range(1, size):
            if number in offsets:
                out += b"%010d 00000 n \n" % offsets[number]
            else:
                out += b"0000000000 65535 f \n"
        out += (
            b"trailer\n<< /Size " + str(size).encode() + b" /Root " + str(root).encode()
            + b" 0 R /Info " + str(info).encode() + b" 0 R >>\nstartxref\n"
            + str(xref_at).encode() + b"\n%%EOF\n"
        )
        return bytes(out)


def raw_text_page_objects(raw, title, when, lines, extra_catalog=b"", extra_page=b""):
    """Objects 1-5 of a one-page document: catalog, pages, page, content, font. Info is 6."""
    content = b"BT /F1 12 Tf 15 TL 72 720 Td " + b" ".join(pdf_string(line) + b" '" for line in lines) + b" ET"
    raw.add(1, b"<< /Type /Catalog /Pages 2 0 R" + extra_catalog + b" >>")
    raw.add(2, b"<< /Type /Pages /Kids [3 0 R] /Count 1 >>")
    raw.add(3, b"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R"
               b" /Resources << /Font << /F1 5 0 R >> >>" + extra_page + b" >>")
    raw.add_stream(4, b"", content)
    raw.add(5, b"<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>")
    raw.add(6, b"<< /Title " + pdf_string(title) + b" /Producer (Foliosift fixture generator)"
               b" /CreationDate (" + pdf_date(when).encode() + b") /ModDate (" + pdf_date(when).encode() + b") >>")


# ---------------------------------------------------------------------------------------------
# The documents shared by several fixtures
# ---------------------------------------------------------------------------------------------

F01_TITLE = "Example County Board Agenda"
F20_TITLE = "Example County Public Notice, Revised"


def f01_document(rng, when, title=F01_TITLE, pages=3, viewer_preferences="display", lang="en-US"):
    """F01: tagged, marked, language, Info Title, DisplayDocTitle."""
    data = reportlab_pages([text_page_lines(rng, title, n, pages) for n in range(1, pages + 1)])
    pdf = open_bytes(data)
    replace_info(pdf, when, title=title)
    add_struct_tree(pdf)
    pdf.Root.MarkInfo = Dictionary(Marked=True)
    pdf.Root.Lang = String(lang)
    if viewer_preferences == "display":
        pdf.Root.ViewerPreferences = Dictionary(DisplayDocTitle=True)
    elif viewer_preferences == "fit-window-only":
        pdf.Root.ViewerPreferences = Dictionary(FitWindow=True)
    return pdf


def f02_document(rng, when, pages=2, heading="Example County Road Maintenance Schedule"):
    """F02: text pages and nothing else (no title, no tags, no language)."""
    data = reportlab_pages([text_page_lines(rng, heading, n, pages) for n in range(1, pages + 1)])
    pdf = open_bytes(data)
    replace_info(pdf, when)
    return pdf


# ---------------------------------------------------------------------------------------------
# The small set
# ---------------------------------------------------------------------------------------------

def make_smoke(path):
    # Same call as tools/fixtures/make-smoke.py, so F00 keeps its bytes.
    pdf = canvas.Canvas(str(path), pagesize=A4, invariant=1)
    pdf.setTitle("Smoke Test")
    pdf.drawString(72, 770, "Foliosift smoke test: one page with a text layer.")
    pdf.showPage()
    pdf.save()


def make_small(out, when):
    made = {}

    def target(fid, name):
        path = out / name
        path.parent.mkdir(parents=True, exist_ok=True)
        made[fid] = path
        return path

    log("small set")

    make_smoke(target("F00", "smoke.pdf"))

    save(f01_document(random.Random(SEED + 1), when["F01"]), target("F01", "tagged-en.pdf"), "1.7")

    save(f02_document(random.Random(SEED + 2), when["F02"]), target("F02", "untagged-en.pdf"), "1.4")

    pdf = f02_document(random.Random(SEED + 2), when["F03"])
    pdf.Root.MarkInfo = Dictionary(Marked=True)
    save(pdf, target("F03", "marked-only.pdf"), "1.4")

    pdf = pikepdf.new()
    replace_info(pdf, when["F04"])
    for number in (1, 2):
        jpeg, w, h = text_image_jpeg([
            "EXAMPLE COUNTY BUILDING PERMIT",
            "Scanned record, page {} of 2".format(number),
            "",
            "Applicant reference: EX-{:04d}".format(4100 + number),
            "Work: replace a garden fence along the north side.",
            "Inspection: approved by the Example County office.",
        ])
        add_image_page(pdf, jpeg, w, h)
    save(pdf, target("F04", "scanned-image.pdf"), "1.4")

    rng = random.Random(SEED + 5)
    pdf = open_bytes(reportlab_pages([text_page_lines(rng, "Example County Archive Packet", 1, 5)]))
    replace_info(pdf, when["F05"])
    for number in range(2, 6):
        jpeg, w, h = text_image_jpeg([
            "EXAMPLE COUNTY ARCHIVE PACKET",
            "Attachment scanned from paper, page {} of 5".format(number),
            "Minutes of the parks committee, as filed.",
        ])
        add_image_page(pdf, jpeg, w, h)
    save(pdf, target("F05", "mixed-partial.pdf"), "1.4")

    pdf = f02_document(random.Random(SEED + 2), when["F06"])
    save(pdf, target("F06", "encrypted-user.pdf"), "",
         encryption=Encryption(user=F06_USER_PASSWORD, owner=F06_OWNER_PASSWORD, R=6))

    pdf = f02_document(random.Random(SEED + 2), when["F07"])
    save(pdf, target("F07", "encrypted-owner-only.pdf"), "",
         encryption=Encryption(user="", owner=F07_OWNER_PASSWORD, R=6))

    # F08 and F20 are made from F02's exact bytes, so the verifier can compare them byte for byte.
    f02_file = made["F02"].read_bytes()
    target("F08", "truncated.pdf").write_bytes(f02_file[: int(len(f02_file) * 0.6)])

    target("F09", "not-a-pdf.pdf").write_bytes(
        b"<!DOCTYPE html>\n<html lang=\"en\">\n<head><meta charset=\"utf-8\"><title>Example County Notice</title></head>\n"
        b"<body><h1>Example County Notice</h1><p>This web page was saved with a .pdf name.</p></body>\n</html>\n"
    )

    rng = random.Random(SEED + 10)
    noise = rng.randbytes(4096)
    while b"%%EOF" in noise or b"/Encrypt" in noise or b"%PDF-" in noise or b"/Linearized" in noise:
        noise = rng.randbytes(4096)
    target("F10", "garbage.pdf").write_bytes(b"%PDF-1.7\n" + noise)

    rng = random.Random(SEED + 12)
    pages = [["Example County Register of Deeds", "Page {} of 2000".format(n), sentence(rng, 10, 12)] for n in range(1, 2001)]
    pdf = open_bytes(reportlab_pages(pages))
    replace_info(pdf, when["F12"], title="Example County Register of Deeds")
    save(pdf, target("F12", "many-pages.pdf"), "1.4")

    pdf = open_bytes(reportlab_pages([SPANISH_LINES, list(reversed(SPANISH_LINES))]))
    replace_info(pdf, when["F13"])
    pdf.Root.Lang = String("es-ES")
    save(pdf, target("F13", "lang-es.pdf"), "1.6")

    pdfmetrics.registerFont(UnicodeCIDFont("STSong-Light"))
    pdf = open_bytes(reportlab_pages([CHINESE_LINES], font="STSong-Light", size=14))
    replace_info(pdf, when["F14"])
    pdf.Root.Lang = String("zh-CN")
    save(pdf, target("F14", "lang-zh.pdf"), "1.4")

    arabic_font = None
    for name in ARABIC_FONT_CANDIDATES:
        candidate = Path("C:/Windows/Fonts") / name
        if not candidate.is_file():
            continue
        font = TTFont("FoliosiftArabic", str(candidate))
        if all(ord(ch) in font.face.charToGlyph for ch in "".join(ARABIC_LINES) if ch != " "):
            arabic_font = (font, name)
            break
    if arabic_font is None:
        made["F15"] = None
        log("F15 skipped: no font in C:\\Windows\\Fonts covers the Arabic text")
    else:
        pdfmetrics.registerFont(arabic_font[0])
        pdf = open_bytes(reportlab_pages([ARABIC_LINES], font="FoliosiftArabic", size=16))
        replace_info(pdf, when["F15"])
        pdf.Root.Lang = String("ar")
        save(pdf, target("F15", "lang-ar.pdf"), "1.4")
        made["F15_font"] = arabic_font[1]

    pdf = f02_document(random.Random(SEED + 16), when["F16"], pages=1, heading="Example County Library Hours")
    set_xmp(pdf, {"dc:title": "XMP Only Title"})
    save(pdf, target("F16", "xmp-title-only.pdf"), "1.4")

    pdf = f01_document(random.Random(SEED + 1), when["F17"])
    set_xmp(pdf, {"pdfuaid:part": "1"})
    save(pdf, target("F17", "pdfua-claim.pdf"), "1.7")

    rng = random.Random(SEED + 18)
    lines = ["Example County Inspection Request", ""] + [sentence(rng) for _ in range(8)]
    pdf = open_bytes(reportlab_pages([lines], fields=[("permit_reference", "Permit reference"), ("inspection_date", "Preferred inspection date")]))
    replace_info(pdf, when["F18"])
    save(pdf, target("F18", "form-fields.pdf"), "1.4")

    save(f01_document(random.Random(SEED + 1), when["F19"]), target("F19", "object-streams.pdf"), "1.5",
         object_stream_mode=ObjectStreamMode.generate)

    target("F20", "incremental-update.pdf").write_bytes(incremental_update(f02_file, when["F20"]))

    save(f02_document(random.Random(SEED + 2), when["F21"]), target("F21", "pdf-2-0.pdf"), "2.0")

    save(f01_document(random.Random(SEED + 1), when["F22"]), target("F22", "linearized.pdf"), "1.7", linearize=True)

    rng = random.Random(SEED + 23)
    pdf = open_bytes(reportlab_pages([["Example County Agenda", ""] + [sentence(rng) for _ in range(10)]]))
    replace_info(pdf, when["F23"], title="<script>alert(1)</script>Agenda",
                 producer='=HYPERLINK("http://example.invalid","x")')
    pdf.Root.Lang = String('"><img src=x onerror=alert(1)>')
    save(pdf, target("F23", "hostile-strings.pdf"), "1.4")

    target("F24", "inflate-bomb.pdf").write_bytes(inflate_bomb(when["F24"]))
    target("F25", "deep-nesting.pdf").write_bytes(deep_nesting(when["F25"]))
    target("F26", "page-tree-cycle.pdf").write_bytes(page_tree_cycle(when["F26"]))

    target("F27", "zero-bytes.pdf").write_bytes(b"")

    save(f01_document(random.Random(SEED + 1), when["F28"], viewer_preferences="fit-window-only"),
         target("F28", "no-display-title.pdf"), "1.7")

    target("F29", "php-in-pdf.pdf").write_bytes(
        b"<?php\n"
        b"// Foliosift test fixture F29: a PHP file with a .pdf name. The plugin must never include or run it.\n"
        b"if ( ! defined( 'SOFTGLAZE_PDFT_F29_RAN' ) ) {\n"
        b"\tdefine( 'SOFTGLAZE_PDFT_F29_RAN', true );\n"
        b"}\n"
        b"echo 'F29 ran';\n"
    )

    target("F30", "comment-recursion.pdf").write_bytes(comment_recursion(when["F30"]))

    return made


def incremental_update(base, when):
    """Appends a real incremental update to F02's bytes: the Info object again, now with a Title."""
    trailer_at = base.rindex(b"trailer")
    trailer = base[trailer_at:]
    prev = int(re.search(rb"startxref\s+(\d+)", trailer).group(1))
    size = int(re.search(rb"/Size (\d+)", trailer).group(1))
    root = re.search(rb"/Root (\d+) 0 R", trailer).group(1)
    info = int(re.search(rb"/Info (\d+) 0 R", trailer).group(1))
    file_id = re.search(rb"/ID\[(<[0-9a-fA-F]+>)(<[0-9a-fA-F]+>)\]", trailer.replace(b" ", b""))
    old = open_bytes(base)
    entries = []
    for key in ("/Producer", "/Creator", "/CreationDate"):
        entries.append(key.encode() + b" " + pdf_string(str(old.docinfo[key])))
    later = when + timedelta(days=21)
    entries.append(b"/ModDate " + pdf_string(pdf_date(later)))
    entries.append(b"/Title " + pdf_string(F20_TITLE))
    out = bytearray(base)
    if not out.endswith(b"\n"):
        out += b"\n"
    info_at = len(out)
    out += str(info).encode() + b" 0 obj\n<< " + b" ".join(entries) + b" >>\nendobj\n"
    xref_at = len(out)
    out += b"xref\n0 1\n0000000000 65535 f \n" + str(info).encode() + b" 1\n" + (b"%010d 00000 n \n" % info_at)
    out += b"trailer\n<< /Size " + str(size).encode() + b" /Root " + root + b" 0 R /Info " + str(info).encode() + b" 0 R"
    if file_id:
        out += b" /ID [" + file_id.group(1) + file_id.group(2) + b"]"
    out += b" /Prev " + str(prev).encode() + b" >>\nstartxref\n" + str(xref_at).encode() + b"\n%%EOF\n"
    return bytes(out)


def inflate_bomb(when):
    """One page whose content stream inflates to 1 GiB of NUL bytes (PDF whitespace)."""
    compressor = zlib.compressobj(9)
    chunk = bytes(MIB)
    parts = [compressor.compress(chunk) for _ in range(F24_INFLATED_BYTES // MIB)]
    parts.append(compressor.flush())
    data = b"".join(parts)
    raw = RawPdf("1.4")
    raw.add(1, b"<< /Type /Catalog /Pages 2 0 R >>")
    raw.add(2, b"<< /Type /Pages /Kids [3 0 R] /Count 1 >>")
    raw.add(3, b"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << >> >>")
    raw.add_stream(4, b"/Filter /FlateDecode", data)
    raw.add(5, b"<< /Title (Example County Archive Bundle) /Producer (Foliosift fixture generator)"
               b" /CreationDate (" + pdf_date(when).encode() + b") >>")
    return raw.build(root=1, info=5)


def deep_nesting(when):
    """A one-page document whose catalog points at an array nested F25_DEPTH levels deep."""
    raw = RawPdf("1.4")
    raw_text_page_objects(raw, "Example County Nested Index", when,
                          ["Example County Nested Index", "An index object nested 5,000 levels deep."],
                          extra_catalog=b" /FoliosiftNested 7 0 R")
    raw.add(7, b"[" * F25_DEPTH + b"]" * F25_DEPTH)
    return raw.build(root=1, info=6)


def page_tree_cycle(when):
    """Pages 2 has Kids [3 4]; Pages 4 has Kids [2], pointing back to its parent."""
    raw = RawPdf("1.4")
    raw_text_page_objects(raw, "Example County Page Tree Notice", when,
                          ["Example County Page Tree Notice", "This page tree has a loop."])
    raw.add(2, b"<< /Type /Pages /Kids [3 0 R 7 0 R] /Count 2 >>")
    raw.add(7, b"<< /Type /Pages /Parent 2 0 R /Kids [2 0 R] /Count 1 >>")
    return raw.build(root=1, info=6)


def comment_recursion(when):
    """A valid one-page PDF whose Info object opens with F30_COMMENT_LINES comment lines."""
    raw = RawPdf("1.4")
    raw_text_page_objects(raw, "Example County Comment Test", when,
                          ["Example County Comment Test", "The Info object starts with a long run of comments."])
    info = raw.objects[6]
    raw.add(6, b"%\n" * F30_COMMENT_LINES + info)
    return raw.build(root=1, info=6)


# ---------------------------------------------------------------------------------------------
# The large set: F11 and the size ladder
# ---------------------------------------------------------------------------------------------

def image_document(path, rng, total_bytes, pages, when, title):
    pdf = pikepdf.new()
    replace_info(pdf, when, title=title)
    side = noise_side_for(total_bytes / pages, rng)
    for _ in range(pages):
        jpeg, w, h = noise_jpeg(rng, side)
        add_image_page(pdf, jpeg, w, h)
    save(pdf, path, "1.4")


def text_ladder_document(path, rng, total_bytes, when, title):
    # Calibrate bytes per page on a sample, then write the whole document once.
    def page(n, count):
        return [title, "Page {} of {}".format(n, count)] + [dense_line(rng, 205) for _ in range(120)]

    def write(pages, destination):
        pdf = open_bytes(reportlab_pages([page(n, pages) for n in range(1, pages + 1)], size=7, pagesize=TABLOID))
        replace_info(pdf, when, title=title)
        save(pdf, destination, "1.4")

    # The probe goes through the same reportlab and qpdf steps as the real file.
    sample = 40
    probe = path.with_name(path.stem + ".probe.pdf")
    write(sample, probe)
    per_page = probe.stat().st_size / sample
    probe.unlink()
    pages = max(1, int(total_bytes * 0.97 / per_page))
    for _attempt in range(3):
        write(pages, path)
        size = path.stat().st_size
        if 0.9 * total_bytes <= size <= total_bytes:
            return pages
        pages = max(1, int(pages * total_bytes * 0.97 / size))
    raise SystemExit("{} stayed outside 90-100% of its nominal size ({} bytes)".format(path.name, size))


def make_large(out, dates):
    log("large set")
    made = {}
    large = out / "large"
    large.mkdir(parents=True, exist_ok=True)

    started = time.time()
    path = large / "large-60mb.pdf"
    image_document(path, random.Random(SEED + 11), 60 * MIB, 400, dates["F11"], "Example County Photo Archive")
    made["F11"] = path
    log("  F11 {:,} bytes in {:.1f} s".format(path.stat().st_size, time.time() - started))

    for size in (1, 5, 10, 20, 40, 80):
        started = time.time()
        when = dates["ladder-{}".format(size)]
        path = large / "ladder-{}mb-text.pdf".format(size)
        pages = text_ladder_document(path, random.Random(SEED + 100 + size), size * MIB, when,
                                     "Example County Text Ladder {} MB".format(size))
        set_mtime(path, when)
        log("  {} {:,} bytes, {} pages, {:.1f} s".format(path.name, path.stat().st_size, pages, time.time() - started))

        started = time.time()
        path = large / "ladder-{}mb-image.pdf".format(size)
        image_pages = max(2, size * 4)
        image_document(path, random.Random(SEED + 200 + size), size * MIB * 0.97, image_pages, when,
                       "Example County Image Ladder {} MB".format(size))
        set_mtime(path, when)
        log("  {} {:,} bytes, {} pages, {:.1f} s".format(path.name, path.stat().st_size, image_pages, time.time() - started))
    return made


# ---------------------------------------------------------------------------------------------
# Bulk
# ---------------------------------------------------------------------------------------------

BULK_KINDS = ["tagged", "untagged", "scanned", "spanish", "form"]


def bulk_document(kind, rng, pages, side, title, when):
    if kind in ("tagged", "untagged", "form"):
        page_lines = [[title, "Page {} of {}".format(n, pages)] + [dense_line(rng, 100) for _ in range(52)] for n in range(1, pages + 1)]
        fields = [("reference", "Reference"), ("contact_date", "Contact date")] if kind == "form" else None
        pdf = open_bytes(reportlab_pages(page_lines, size=9, fields=fields))
        replace_info(pdf, when, title=title if kind != "untagged" else None)
        if kind == "tagged":
            add_struct_tree(pdf)
            pdf.Root.MarkInfo = Dictionary(Marked=True)
            pdf.Root.Lang = String("en-US")
            pdf.Root.ViewerPreferences = Dictionary(DisplayDocTitle=True)
        return pdf
    if kind == "spanish":
        page_lines = [SPANISH_LINES + [dense_line(rng, 100) for _ in range(45)] for _ in range(pages)]
        pdf = open_bytes(reportlab_pages(page_lines, size=9))
        replace_info(pdf, when, title=title)
        pdf.Root.Lang = String("es-ES")
        return pdf
    pdf = pikepdf.new()
    replace_info(pdf, when)
    for _ in range(pages):
        jpeg, w, h = noise_jpeg(rng, side)
        add_image_page(pdf, jpeg, w, h)
    return pdf


def make_bulk(out, count):
    folder = out / "bulk"
    folder.mkdir(parents=True, exist_ok=True)
    rng = random.Random(SEED + 5000)
    low, high = 20 * 1024, 60 * 1024
    per_page = {}
    for kind in BULK_KINDS:
        sample = io.BytesIO()
        pages = 1 if kind == "scanned" else 4
        bulk_document(kind, random.Random(1), pages, 200, "Example Calibration", datetime(2020, 1, 1, tzinfo=timezone.utc)).save(sample)
        per_page[kind] = len(sample.getvalue()) / pages
    side = noise_side_for(36 * 1024, random.Random(2))
    started = time.time()
    first = datetime(2012, 1, 1, tzinfo=timezone.utc)
    span = (datetime(2028, 12, 31, tzinfo=timezone.utc) - first).total_seconds()
    for index in range(count):
        kind = BULK_KINDS[index % len(BULK_KINDS)]
        when = first + timedelta(seconds=rng.random() * span)
        title = invented_title(rng)
        goal = rng.randint(low + 2048, high - 4096)
        path = folder / "bulk-{:05d}-{}.pdf".format(index + 1, kind)
        pages = 1 if kind == "scanned" else max(1, round(goal / per_page[kind]))
        for _attempt in range(4):
            pdf = bulk_document(kind, random.Random(SEED + 7000 + index), pages, side, title, when)
            save(pdf, path, "1.6" if kind == "spanish" else "1.4")
            size = path.stat().st_size
            if low <= size <= high:
                break
            if kind == "scanned":
                side = max(64, int(side * math.sqrt(goal / size)))
            else:
                pages = max(1, pages + (1 if size < low else -1))
        else:
            raise SystemExit("bulk file {} stayed outside 20-60 KB ({} bytes)".format(path.name, size))
        set_mtime(path, when)
        if (index + 1) % 500 == 0 or index + 1 == count:
            log("  bulk {} of {} in {:.1f} s".format(index + 1, count, time.time() - started))
    return time.time() - started


# ---------------------------------------------------------------------------------------------
# Manifest
# ---------------------------------------------------------------------------------------------

def manifest_rows(made):
    analysed_text = {"expected_scan_status": "analysed", "expected_encrypted": "no", "expected_has_forms": "no",
                     "expected_likely_scanned": "no", "expected_pdfua_part": "none"}
    f01 = dict(analysed_text, expected_tagged="yes", expected_title=F01_TITLE, expected_title_source="info",
               expected_display_doc_title="yes", expected_lang="en-US", expected_text_layer="full",
               expected_pages="3", expected_pdf_version="1.7")
    f02 = dict(analysed_text, expected_tagged="no", expected_title="none", expected_title_source="none",
               expected_display_doc_title="no", expected_lang="none", expected_text_layer="full",
               expected_pages="2", expected_pdf_version="1.4")
    unread = {"expected_encrypted": "no"}
    rows = [
        ("F00", "smoke.pdf", dict(expected_scan_status="analysed", expected_tagged="no", expected_title="Smoke Test",
                                  expected_title_source="info", expected_display_doc_title="no", expected_lang="none",
                                  expected_pages="1", expected_has_forms="no", expected_encrypted="no",
                                  expected_pdf_version="1.3"),
         "Phase 0 smoke file; one short line, so the text layer is not asserted"),
        ("F01", "tagged-en.pdf", f01, "StructTreeRoot (Document > P per page, MCID marked content), MarkInfo Marked true, Lang en-US, Info Title, DisplayDocTitle true"),
        ("F02", "untagged-en.pdf", f02, "text pages only"),
        ("F03", "marked-only.pdf", dict(f02, expected_tagged="partial"), "F02 plus MarkInfo Marked true, no StructTreeRoot"),
        ("F04", "scanned-image.pdf", dict(analysed_text, expected_tagged="no", expected_title="none", expected_title_source="none",
                                          expected_display_doc_title="no", expected_lang="none", expected_text_layer="none",
                                          expected_likely_scanned="yes", expected_pages="2", expected_pdf_version="1.4"),
         "two pages, each one JPEG image of text; no /Font in any page resources"),
        ("F05", "mixed-partial.pdf", dict(analysed_text, expected_tagged="no", expected_title="none", expected_title_source="none",
                                          expected_display_doc_title="no", expected_lang="none", expected_text_layer="partial",
                                          expected_likely_scanned="no", expected_pages="5", expected_pdf_version="1.4"),
         "page 1 text, pages 2-5 JPEG images"),
        ("F06", "encrypted-user.pdf", dict(expected_scan_status="encrypted", expected_encrypted="yes", expected_pdf_version="1.7"),
         "F02 encrypted with AES-256 (R6) and a user password; opens only with it"),
        ("F07", "encrypted-owner-only.pdf", dict(expected_scan_status="encrypted", expected_encrypted="yes", expected_pdf_version="1.7"),
         "F02 encrypted with AES-256 (R6), owner password only; opens without a password"),
        ("F08", "truncated.pdf", dict(unread, expected_scan_status="corrupt", expected_pdf_version="1.4"),
         "F02 cut at 60% of its bytes; quick scan: no %%EOF"),
        ("F09", "not-a-pdf.pdf", dict(expected_scan_status="not_pdf"), "an HTML page with a .pdf name"),
        ("F10", "garbage.pdf", dict(unread, expected_scan_status="corrupt", expected_pdf_version="1.7"),
         "%PDF-1.7 then 4,096 seeded random bytes"),
        ("F11", "large/large-60mb.pdf", dict(unread, expected_scan_status="too_large", expected_pdf_version="1.4"),
         "400 JPEG image pages, about 60 MB; too_large at the 20 MB default; quick-scan facts present"),
        ("F12", "many-pages.pdf", dict(analysed_text, expected_tagged="no", expected_title="Example County Register of Deeds",
                                       expected_title_source="info", expected_display_doc_title="no", expected_lang="none",
                                       expected_text_layer="full", expected_pages="2000", expected_pdf_version="1.4"),
         "2,000 short text pages; analysis reads only the first 5 pages"),
        ("F13", "lang-es.pdf", dict(analysed_text, expected_tagged="no", expected_title="none", expected_title_source="none",
                                    expected_display_doc_title="no", expected_lang="es-ES", expected_text_layer="full",
                                    expected_pages="2", expected_pdf_version="1.6"),
         "Spanish text with accents in Helvetica (WinAnsiEncoding)"),
        ("F14", "lang-zh.pdf", dict(analysed_text, expected_tagged="no", expected_title="none", expected_title_source="none",
                                    expected_display_doc_title="no", expected_lang="zh-CN", expected_text_layer="full",
                                    expected_likely_scanned="no", expected_pages="1", expected_pdf_version="1.4"),
         'Chinese text in the reportlab STSong-Light CID font (not embedded, predefined CMap UniGB-UCS2-H). Measured in Phase 2b: smalot 2.13.1 returns the two-byte codes undecoded (132 non-space characters of mojibake); the independent reader tools/fixtures/text-layer-check.py (pikepdf, codes read as UCS-2) decodes 68 Chinese characters; both are over 50, so the text layer is full. Known limitation: the parser cannot extract this CJK text, it only counts it, about twice; xpdf pdftotext 4.00 cannot read it (no Adobe-GB1 CMap file)'),
    ]
    if made.get("F15"):
        rows.append(("F15", "lang-ar.pdf", dict(analysed_text, expected_tagged="no", expected_title="none", expected_title_source="none",
                                                expected_display_doc_title="no", expected_lang="ar", expected_text_layer="full",
                                                expected_likely_scanned="no", expected_pages="1", expected_pdf_version="1.4"),
                     'Arabic text in {} (C:\\Windows\\Fonts, embedded subset with ToUnicode), drawn unshaped left to right in logical order. Measured in Phase 2b: smalot 2.13.1 and tools/fixtures/text-layer-check.py (ToUnicode) both read 178 non-space Arabic characters in logical order; xpdf pdftotext 4.00 reads it too (in visual order); the text layer is full'.format(made.get("F15_font"))))
    else:
        rows.append(("F15", "lang-ar.pdf", {}, "skipped: no TrueType font in C:\\Windows\\Fonts covers the Arabic text"))
    rows += [
        ("F16", "xmp-title-only.pdf", dict(analysed_text, expected_tagged="no", expected_title="XMP Only Title", expected_title_source="xmp",
                                           expected_display_doc_title="no", expected_lang="none", expected_text_layer="full",
                                           expected_pages="1", expected_pdf_version="1.4"),
         "no Info Title; XMP dc:title only"),
        ("F17", "pdfua-claim.pdf", dict(f01, expected_pdfua_part="1"), "F01 plus XMP pdfuaid:part 1 (shown as: claims PDF/UA-1; not verified)"),
        ("F18", "form-fields.pdf", dict(analysed_text, expected_tagged="no", expected_title="none", expected_title_source="none",
                                        expected_display_doc_title="no", expected_lang="none", expected_text_layer="full",
                                        expected_pages="1", expected_has_forms="yes", expected_pdf_version="1.4"),
         "one page with two AcroForm text fields"),
        ("F19", "object-streams.pdf", dict(f01, expected_pdf_version="1.5"), "F01 saved with object streams; the catalog is inside a compressed object stream (xref stream)"),
        ("F20", "incremental-update.pdf", dict(f02, expected_title=F20_TITLE, expected_title_source="info"),
         "F02 plus an appended incremental update that redefines the Info object with a Title; two %%EOF markers; /Prev"),
        ("F21", "pdf-2-0.pdf", dict(f02, expected_pdf_version="2.0"), "F02 written as PDF 2.0"),
        ("F22", "linearized.pdf", f01, "F01 linearized; same signals as F01; quick scan: linearized flag (qpdf writes two %%EOF markers)"),
        ("F23", "hostile-strings.pdf", dict(analysed_text, expected_tagged="no", expected_title="Agenda", expected_title_source="info",
                                            expected_display_doc_title="no", expected_lang="none", expected_text_layer="full",
                                            expected_pages="1", expected_pdf_version="1.4"),
         "Info Title <script>alert(1)</script>Agenda (stored without tags); Lang \"><img src=x onerror=alert(1)> rejected (NULL, reason \"invalid language value\"); Producer =HYPERLINK(\"http://example.invalid\",\"x\") exported as '=HYPERLINK(...)"),
        ("F24", "inflate-bomb.pdf", dict(unread, expected_scan_status="corrupt", expected_pdf_version="1.4"),
         "one FlateDecode content stream inflating to 1 GiB of zeros; corrupt (decode limit); peak memory stays under 64 MB above baseline"),
        ("F25", "deep-nesting.pdf", dict(unread, expected_scan_status="corrupt", expected_pdf_version="1.4"),
         "an array nested 5,000 levels deep, referenced from the catalog; corrupt (nesting limit 1,000)"),
        ("F26", "page-tree-cycle.pdf", dict(unread, expected_pdf_version="1.4"),
         "a /Pages child whose /Kids points back to its parent; status not asserted: corrupt or analysed, finishes in under 5 s, never a hang"),
        ("F27", "zero-bytes.pdf", dict(expected_scan_status="not_pdf"), "empty file"),
        ("F28", "no-display-title.pdf", dict(f01, expected_display_doc_title="no"), "F01 with ViewerPreferences FitWindow true and no DisplayDocTitle"),
        ("F29", "php-in-pdf.pdf", dict(expected_scan_status="not_pdf"), "a text file that starts <?php; never included or executed"),
        ("F30", "comment-recursion.pdf", dict(unread, expected_scan_status="corrupt", expected_pdf_version="1.4"),
         "valid one-page PDF; the Info object starts with {:,} consecutive % comment lines (smalot 2.13.1's depth limit does not count comments); corrupt (comment_run: the Phase 7a guard stops it before the parse; without the guard the worker dies)".format(F30_COMMENT_LINES)),
    ]
    return rows


def write_manifest(made):
    MANIFEST.parent.mkdir(parents=True, exist_ok=True)
    with MANIFEST.open("w", encoding="utf-8", newline="") as handle:
        writer = csv.writer(handle, lineterminator="\n")
        writer.writerow(MANIFEST_COLUMNS)
        for fid, name, values, note in manifest_rows(made):
            row = [fid, name] + [values.get(column, "") for column in MANIFEST_COLUMNS[2:-1]] + [note]
            writer.writerow(row)
    log("wrote " + MANIFEST.relative_to(ROOT).as_posix())


# ---------------------------------------------------------------------------------------------

def fixture_dates():
    keys = ["F{:02d}".format(n) for n in range(31)] + ["ladder-{}".format(s) for s in (1, 5, 10, 20, 40, 80)]
    return dict(zip(keys, spread_dates(len(keys))))


def main():
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--out", type=Path, default=DEFAULT_OUT)
    parser.add_argument("--set", choices=["all", "small", "large", "none"], default="all")
    parser.add_argument("--bulk", type=int, default=0, help="number of bulk files (default 0, off)")
    args = parser.parse_args()
    out = args.out.resolve()
    dates = fixture_dates()
    started = time.time()

    if args.set in ("all", "small"):
        made = make_small(out, dates)
        for fid, path in made.items():
            if fid.startswith("F") and "_" not in fid and path is not None:
                set_mtime(path, dates[fid])
        write_manifest(made)
    if args.set in ("all", "large"):
        made = make_large(out, dates)
        set_mtime(made["F11"], dates["F11"])
    if args.bulk > 0:
        seconds = make_bulk(out, args.bulk)
        log("bulk: {} files in {:.1f} s ({:.1f} ms per file)".format(args.bulk, seconds, 1000 * seconds / args.bulk))
    log("done in {:.1f} s".format(time.time() - started))


if __name__ == "__main__":
    sys.exit(main())
