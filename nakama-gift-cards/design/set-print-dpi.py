"""Marca las plantillas de imprenta como 300 dpi (91.6 x 60 mm con sangrado).

Edge guarda las capturas sin resolución física; sin este paso algunos
programas de imprenta las abren a 72 o 96 dpi y cambian el tamaño.
Uso: python set-print-dpi.py <carpeta assets/print>
"""
import pathlib
import sys

from PIL import Image

folder = pathlib.Path(sys.argv[1])
for path in sorted(folder.glob("*.png")):
    with Image.open(path) as image:
        image.load()
        image.save(path, dpi=(300, 300), optimize=True)
    print(f"{path.name}: 300 dpi")
