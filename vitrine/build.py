"""Assemble the DigiCSN landing page using the locally purchased Framo ZIP."""
import argparse
import re
from pathlib import Path
from shutil import copy2, copytree
from zipfile import ZipFile

FILES = (
    "css/icons.css",
    "css/app.css",
    "css/vendor.css",
    "css/demos/demo-banking-1.css",
    "css/themes/demo-banking-1.css",
    "js/entrance.js",
    "js/vendor.js",
    "js/main.js",
)

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("archive", type=Path, help="Framo archive from ThemeForest")
parser.add_argument("destination", type=Path, help="New output directory")
args = parser.parse_args()
source = Path(__file__).resolve().parent

with ZipFile(args.archive) as archive:
    fonts = [
        name.removeprefix("framo-html/assets/")
        for name in archive.namelist()
        if re.fullmatch(r"framo-html/assets/fonts/Phosphor(?:-[A-Za-z]+)?\.woff2", name)
    ]
    files = {
        path: archive.read(f"framo-html/assets/{path}") for path in (*FILES, *fonts)
    }

args.destination.mkdir(parents=True, exist_ok=False)
for path, content in files.items():
    target = args.destination / "framo" / path
    target.parent.mkdir(parents=True, exist_ok=True)
    if path == "js/main.js":
        content = content.replace(
            b"'Close navigation menu' : 'Open navigation menu'",
            b"'Fermer la navigation' : 'Ouvrir la navigation'",
        )
    target.write_bytes(content)

for name in ("index.html", "style.css"):
    copy2(source / name, args.destination / name)
copytree(source / "assets", args.destination / "assets")
