"""Rebuild the small public icon fonts. Requires fonttools[woff] and brotli."""
from pathlib import Path

from fontTools import subset
from fontTools.ttLib import TTFont

root = Path(__file__).resolve().parent.parent


def build(source, name, characters):
    font = TTFont(root / "vendor/webfonts" / source, recalcTimestamp=False)
    options = subset.Options()
    options.name_IDs += [13, 14]  # Keep the upstream license and license URL.
    subsetter = subset.Subsetter(options=options)
    assert set(characters) <= font.getBestCmap().keys()
    subsetter.populate(unicodes=characters)
    subsetter.subset(font)
    for key in (1, 3, 4, 6, 16):
        for record in font["name"].names:
            if record.nameID == key:
                record.string = name.encode(record.getEncoding())
    font.save(root / "fonts" / (name + ".woff2"))


# Instagram, TikTok, WhatsApp.
build("fa-brands-400.woff2", "BSCBrands", [0xF16D, 0xE07B, 0xF232])
# Arrows, visibility controls and product ratings.
build("fa-solid-900.woff2", "BSCSolid", [0xF106, 0xF107, 0xF06E, 0xF070, 0xF004])
