"""Run with the Illustrator PDF as the only argument. Requires PyMuPDF."""
import base64
import json
from pathlib import Path
import re
import sys
import zlib

import fitz


def font_subset(doc, xref, number, base_font):
    """Keep the embedded print subset and its widths, with local PDF object IDs."""
    descriptor = int(doc.xref_get_key(xref, "FontDescriptor")[1].split()[0])
    program = int(doc.xref_get_key(descriptor, "FontFile2")[1].split()[0])
    first = int(doc.xref_get_key(xref, "FirstChar")[1])
    widths = doc.xref_get_key(xref, "Widths")[1].strip("[]").split()
    codes = bytes(first + i for i, width in enumerate(widths) if int(width))
    glyphs = doc.xref_stream(program)
    encoded = base64.a85encode(zlib.compress(glyphs, 9)).decode("ascii") + "~>"
    # Use the same WinAnsi widths to wrap the preview and the printable PDF.
    font = fitz.Font(base_font)
    alphabet = bytes(range(32, 256)).decode("cp1252", errors="ignore")
    advances = {ch: round(font.glyph_advance(ord(ch)) * 1000) for ch in alphabet}
    doc.xref_set_key(xref, "FontDescriptor", f"{number + 1} 0 R")
    doc.xref_set_key(descriptor, "FontFile2", f"{number + 2} 0 R")
    return {
        "characters": codes.decode("cp1252"),
        "advances": advances,
        "objects": {
            number: doc.xref_object(xref, compressed=True),
            number + 1: doc.xref_object(descriptor, compressed=True),
            number + 2: (
                f"<< /Filter [/ASCII85Decode /FlateDecode] /Length {len(encoded)} "
                f"/Length1 {len(glyphs)} >>\nstream\n{encoded}\nendstream"
            ),
        },
    }


# Never export the PDF itself, order text, or Illustrator metadata.
root = Path(__file__).resolve().parents[1]
with fitz.open(sys.argv[1]) as source:
    page = source[0]
    if (round(page.rect.width, 3), round(page.rect.height, 3)) != (283.465, 433.701):
        raise ValueError("Unexpected label dimensions")
    drawing = re.sub(rb"^BT\b.*?^ET\b", b"", page.read_contents(), flags=re.M | re.S)
    for marker in (b"/OC /MC0 BDC", b"/GS0 gs", b"EMC"):
        drawing = drawing.replace(marker, b"")
    fonts = {}
    for xref, _, _, name, _, encoding in page.get_fonts():
        family = name.split("+")[-1]
        if family in ("Helvetica", "Helvetica-Bold") and encoding == "WinAnsiEncoding":
            key, number = ("F1", 6) if family == "Helvetica" else ("F2", 9)
            fonts[key] = font_subset(source, xref, number, "helv" if key == "F1" else "hebo")
    if set(fonts) != {"F1", "F2"}:
        raise ValueError("Missing label fonts")

operators = b"q Q cm m l c h re f S k K W n w".split()
for token in drawing.split():
    if token not in operators and not re.fullmatch(rb"-?\d+(?:\.\d+)?", token):
        raise ValueError("Unexpected data in label artwork")

drawing = b" ".join(drawing.split()).replace(b" Q ", b" Q\n") + b"\n"
with fitz.open() as clean:
    page = clean.new_page(width=283.465, height=433.701)
    stream = clean.get_new_xref()
    clean.update_object(stream, "<<>>")
    clean.update_stream(stream, drawing)
    page.set_contents(stream)
    if len(page.get_drawings()) != 97 or page.get_text():
        raise ValueError("Unexpected label artwork")
    svg = page.get_svg_image().replace("#121618", "#181817")  # Match the printed smile.

(root / "admin/order-label-artwork.txt").write_bytes(drawing)
(root / "admin/order-label-fonts.json").write_text(
    json.dumps(fonts, indent=2) + "\n", encoding="ascii", newline="\n"
)
(root / "images/bsc-order-label.svg").write_text(svg, encoding="utf-8", newline="\n")
