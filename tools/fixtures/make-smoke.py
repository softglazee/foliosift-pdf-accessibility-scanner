"""Writes dev/fixtures/pdf/smoke.pdf: one text page, Info Title "Smoke Test" (fixture F00).

Run from anywhere: tools/.venv/Scripts/python.exe -I tools/fixtures/make-smoke.py
"""
from pathlib import Path

from reportlab.lib.pagesizes import A4
from reportlab.pdfgen import canvas

out = Path(__file__).resolve().parents[2] / "dev" / "fixtures" / "pdf" / "smoke.pdf"
out.parent.mkdir(parents=True, exist_ok=True)
# invariant=1 fixes the creation date and file ID, so the bytes are the same on every run.
pdf = canvas.Canvas(str(out), pagesize=A4, invariant=1)
pdf.setTitle("Smoke Test")
pdf.drawString(72, 770, "Foliosift smoke test: one page with a text layer.")
pdf.showPage()
pdf.save()
print(out, out.stat().st_size, "bytes")
