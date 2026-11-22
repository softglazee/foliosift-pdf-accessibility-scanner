"""Page-dense PDFs for measuring parser memory per page and per object. Dev only.

The size ladder of make-fixtures.py covers text-heavy and image-heavy files; the worst ratio of peak memory to
file size there came from F12 (2,000 short pages in 1 MB). This writes the same kind of file at
larger sizes, so the memory factor is decided from more than one point:

  pages-plain-<n>.pdf   n pages, each with its own short content stream, classic xref table
                        (about 500 bytes per page, F12's density)
  pages-objstm-<n>.pdf  n pages whose dictionaries sit in compressed object streams and share one
                        content stream, with a cross-reference stream (PDF 1.5): many objects per
                        byte, the densest layout a real writer produces
  squeeze-<n>.pdf       n pages of 2,000 repetitive text lines each, Flate level 9: content
                        streams that decode to many times the file size

Standard library only. Usage: python -I tools/fixtures/make-page-ladder.py <out-dir>
"""

import sys
import zlib
from pathlib import Path


def plain(n):
    objects = {}
    objects[1] = b"<< /Type /Catalog /Pages 2 0 R >>"
    objects[3] = b"<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>"
    kids = []
    num = 4
    for i in range(1, n + 1):
        page, content = num, num + 1
        num += 2
        kids.append(b"%d 0 R" % page)
        text = b"BT /F1 12 Tf 72 720 Td (Example register page %d of %d) Tj ET" % (i, n)
        objects[content] = b"<< /Length %d >>\nstream\n%s\nendstream" % (len(text), text)
        objects[page] = (b"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] "
                         b"/Resources << /Font << /F1 3 0 R >> >> /Contents %d 0 R >>" % content)
    objects[2] = b"<< /Type /Pages /Count %d /Kids [%s] >>" % (n, b" ".join(kids))
    objects[num] = b"<< /Title (Example page-dense register) /Producer (make-page-ladder.py) >>"
    info = num
    out = bytearray(b"%PDF-1.4\n%\xe2\xe3\xcf\xd3\n")
    offsets = {}
    for k in sorted(objects):
        offsets[k] = len(out)
        out += b"%d 0 obj\n" % k + objects[k] + b"\nendobj\n"
    xref = len(out)
    size = max(objects) + 1
    out += b"xref\n0 %d\n0000000000 65535 f \n" % size
    for k in range(1, size):
        out += b"%010d 00000 n \n" % offsets[k]
    out += b"trailer\n<< /Size %d /Root 1 0 R /Info %d 0 R >>\nstartxref\n%d\n%%%%EOF\n" % (size, info, xref)
    return bytes(out)


def objstm(n, per_stream=1000):
    # Numbering: 1 catalog, 2 pages, 3 font, 4 shared content, 5.. page dicts, then object streams, info, xref stream.
    in_streams = {}
    text = b"BT /F1 12 Tf 72 720 Td (Example register page) Tj ET"
    first_page = 5
    kids = []
    for i in range(n):
        num = first_page + i
        kids.append(b"%d 0 R" % num)
        in_streams[num] = (b"<</Type/Page/Parent 2 0 R/MediaBox[0 0 612 792]"
                           b"/Resources<</Font<</F1 3 0 R>>>>/Contents 4 0 R>>")
    in_streams[1] = b"<</Type/Catalog/Pages 2 0 R>>"
    in_streams[2] = b"<</Type/Pages/Count %d/Kids[%s]>>" % (n, b" ".join(kids))
    in_streams[3] = b"<</Type/Font/Subtype/Type1/BaseFont/Helvetica>>"
    numbers = sorted(in_streams)
    next_num = first_page + n
    out = bytearray(b"%PDF-1.5\n%\xe2\xe3\xcf\xd3\n")
    entries = {0: (0, 0, 65535)}
    content_off = len(out)
    out += b"4 0 obj\n<< /Length %d >>\nstream\n%s\nendstream\nendobj\n" % (len(text), text)
    entries[4] = (1, content_off, 0)
    for start in range(0, len(numbers), per_stream):
        chunk = numbers[start:start + per_stream]
        stm = next_num
        next_num += 1
        header = bytearray()
        body = bytearray()
        for index, num in enumerate(chunk):
            header += b"%d %d " % (num, len(body))
            body += in_streams[num] + b" "
            entries[num] = (2, stm, index)
        data = zlib.compress(bytes(header) + bytes(body), 9)
        offset = len(out)
        out += (b"%d 0 obj\n<< /Type /ObjStm /N %d /First %d /Filter /FlateDecode /Length %d >>\nstream\n"
                % (stm, len(chunk), len(header), len(data))) + data + b"\nendstream\nendobj\n"
        entries[stm] = (1, offset, 0)
    info = next_num
    next_num += 1
    entries[info] = (1, len(out), 0)
    out += b"%d 0 obj\n<< /Title (Example page-dense register) /Producer (make-page-ladder.py) >>\nendobj\n" % info
    xref_num = next_num
    size = xref_num + 1
    entries[xref_num] = (1, len(out), 0)
    rows = bytearray()
    for k in range(size):
        t, a, b = entries.get(k, (0, 0, 0))
        rows += bytes([t]) + a.to_bytes(4, "big") + b.to_bytes(2, "big")
    data = zlib.compress(bytes(rows), 9)
    xref = len(out)
    out += (b"%d 0 obj\n<< /Type /XRef /Size %d /W [1 4 2] /Root 1 0 R /Info %d 0 R /Filter /FlateDecode /Length %d >>\nstream\n"
            % (xref_num, size, info, len(data))) + data + b"\nendstream\nendobj\n"
    out += b"startxref\n%d\n%%%%EOF\n" % xref
    return bytes(out)


def squeeze(n, lines=2000):
    objects = {1: b"<< /Type /Catalog /Pages 2 0 R >>", 3: b"<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>"}
    kids = []
    num = 4
    for p in range(n):
        text = b"".join(b"BT /F1 9 Tf 40 %d Td (Example County register line %04d of page %d: permit fee schedule) Tj ET\n"
                        % (780 - (i % 80) * 9, i, p) for i in range(lines))
        data = zlib.compress(text, 9)
        objects[num + 1] = b"<< /Length %d /Filter /FlateDecode >>\nstream\n" % len(data) + data + b"\nendstream"
        objects[num] = (b"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] "
                        b"/Resources << /Font << /F1 3 0 R >> >> /Contents %d 0 R >>" % (num + 1))
        kids.append(b"%d 0 R" % num)
        num += 2
    objects[2] = b"<< /Type /Pages /Count %d /Kids [%s] >>" % (n, b" ".join(kids))
    out = bytearray(b"%PDF-1.4\n%\xe2\xe3\xcf\xd3\n")
    offsets = {}
    for k in sorted(objects):
        offsets[k] = len(out)
        out += b"%d 0 obj\n" % k + objects[k] + b"\nendobj\n"
    xref = len(out)
    size = max(objects) + 1
    out += b"xref\n0 %d\n0000000000 65535 f \n" % size
    for k in range(1, size):
        out += b"%010d 00000 n \n" % offsets[k]
    out += b"trailer\n<< /Size %d /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n" % (size, xref)
    return bytes(out)


def main():
    if len(sys.argv) != 2:
        print(__doc__)
        return 3
    target = Path(sys.argv[1])
    target.mkdir(parents=True, exist_ok=True)
    for n in (4000, 10000, 20000, 40000):
        data = plain(n)
        (target / ("pages-plain-%d.pdf" % n)).write_bytes(data)
        print("pages-plain-%d.pdf %d bytes" % (n, len(data)))
    for n in (2000, 10000, 40000, 100000):
        data = objstm(n)
        (target / ("pages-objstm-%d.pdf" % n)).write_bytes(data)
        print("pages-objstm-%d.pdf %d bytes" % (n, len(data)))
    for n in (100, 400, 1000):
        data = squeeze(n)
        (target / ("squeeze-%d.pdf" % n)).write_bytes(data)
        print("squeeze-%d.pdf %d bytes" % (n, len(data)))
    return 0


if __name__ == "__main__":
    sys.exit(main())
