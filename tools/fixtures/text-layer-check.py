"""Independent text-layer reader for the language fixtures (F13, F14, F15 and any file given).

Dev tool, never shipped; shares no code with the plugin or the generator. It walks each page's
content stream with pikepdf (qpdf), follows the font set by every Tf operator, and decodes the
strings of the text-showing operators (Tj, TJ, ' and ") itself:
  - a Type0 font with the predefined CMap UniGB-UCS2-H: the two-byte codes are UCS-2, so they
    decode as UTF-16BE;
  - a font with a /ToUnicode CMap: codes are mapped through its bfchar and bfrange entries;
  - other simple fonts: WinAnsiEncoding (cp1252).
It prints, per page, the number of non-space characters it decoded and the start of the text,
so the plugin's text-layer verdict can be checked against a second reader.

Usage: tools/.venv/Scripts/python.exe -I tools/fixtures/text-layer-check.py [file.pdf ...]
"""

import re
import sys
from pathlib import Path

import pikepdf

ROOT = Path(__file__).resolve().parents[2]
DEFAULT = [ROOT / 'dev/fixtures/pdf' / name for name in ('lang-es.pdf', 'lang-zh.pdf', 'lang-ar.pdf')]
SAMPLE_PAGES = 5


def parse_tounicode(stream_bytes):
    """Returns (code_length, mapping) from a ToUnicode CMap."""
    text = stream_bytes.decode('latin-1')
    mapping = {}
    length = 1
    for block in re.findall(r'begincodespacerange(.*?)endcodespacerange', text, re.S):
        for low, _high in re.findall(r'<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>', block):
            length = max(length, len(low) // 2)
    for block in re.findall(r'beginbfchar(.*?)endbfchar', text, re.S):
        for src, dst in re.findall(r'<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>', block):
            mapping[int(src, 16)] = bytes.fromhex(dst).decode('utf-16-be', 'replace')
    for block in re.findall(r'beginbfrange(.*?)endbfrange', text, re.S):
        for low, high, rest in re.findall(r'<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*(<[0-9A-Fa-f]+>|\[[^\]]*\])', block):
            low_i, high_i = int(low, 16), int(high, 16)
            if rest.startswith('<'):
                start = int(rest[1:-1], 16)
                width = len(rest[1:-1]) // 2
                for offset, code in enumerate(range(low_i, high_i + 1)):
                    mapping[code] = (start + offset).to_bytes(width, 'big').decode('utf-16-be', 'replace')
            else:
                for offset, dst in enumerate(re.findall(r'<([0-9A-Fa-f]+)>', rest)):
                    mapping[low_i + offset] = bytes.fromhex(dst).decode('utf-16-be', 'replace')
    return length, mapping


def decoder_for(font):
    """Returns (description, function bytes -> str) for one font dictionary."""
    encoding = font.get('/Encoding')
    if font.get('/Subtype') == '/Type0' and isinstance(encoding, pikepdf.Name) and str(encoding) == '/UniGB-UCS2-H':
        return 'UniGB-UCS2-H as UCS-2', lambda raw: raw.decode('utf-16-be', 'replace')
    if '/ToUnicode' in font:
        length, mapping = parse_tounicode(font.ToUnicode.read_bytes())

        def decode(raw):
            out = []
            for i in range(0, len(raw) - length + 1, length):
                out.append(mapping.get(int.from_bytes(raw[i:i + length], 'big'), '�'))
            return ''.join(out)
        return 'ToUnicode (%d-byte codes, %d entries)' % (length, len(mapping)), decode
    return 'WinAnsiEncoding', lambda raw: raw.decode('cp1252', 'replace')


def page_text(page):
    fonts = page.Resources.get('/Font', {}) if '/Resources' in page else {}
    decoders = {}
    current = None
    used = set()
    parts = []
    for operands, operator in pikepdf.parse_content_stream(page):
        op = str(operator)
        if op == 'Tf':
            name = str(operands[0])
            if name not in decoders and name in fonts:
                decoders[name] = decoder_for(fonts[name])
            current = decoders.get(name)
            if current:
                used.add(current[0])
        elif op in ('Tj', "'", '"', 'TJ') and current:
            items = operands[0] if op == 'TJ' else operands[-1:]
            for item in items:
                if isinstance(item, pikepdf.String):
                    parts.append(current[1](bytes(item)))
            parts.append(' ')
    return ''.join(parts), sorted(used)


def main(paths):
    # -I ignores PYTHONIOENCODING, and the Windows console default cannot print CJK or Arabic.
    sys.stdout.reconfigure(encoding='utf-8')
    for path in paths:
        pdf = pikepdf.open(path)
        print('==', Path(path).name, '/Lang', pdf.Root.get('/Lang'))
        total = 0
        for number, page in enumerate(pdf.pages[:SAMPLE_PAGES], 1):
            text, fonts = page_text(page)
            count = len(re.findall(r'[^\s]', text))
            total += count
            print('  page %d: %d non-space characters, fonts: %s' % (number, count, '; '.join(fonts) or 'none'))
            print('    text: %s' % re.sub(r'\s+', ' ', text).strip()[:90])
        print('  sampled pages: %d, characters: %d' % (min(SAMPLE_PAGES, len(pdf.pages)), total))
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:] or DEFAULT))
