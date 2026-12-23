"""Generate the three fictional demo report files used by the DemoSeeder.

    python scripts/generate_demo_reports.py      (needs pymupdf and pillow: medimind-ai-engine/requirements.txt)

Writes to backend/database/seeders/files/:
  cbc-report.pdf      text PDF (has a text layer, so no OCR): CBC with ONE value outside its printed range
  audiogram-scan.png  a "scanned" audiogram summary (image only, grey, slightly noisy): exercises OCR
  lab-photo.jpg       a phone photo of a lab slip (rotated, uneven light): exercises OCR + rotation fix

Everything here is invented. The patients do not exist.
"""

import random
from pathlib import Path

import pymupdf as fitz
from PIL import Image, ImageDraw, ImageFilter, ImageFont

OUT = Path(__file__).resolve().parent.parent / "backend" / "database" / "seeders" / "files"
random.seed(7)  # reproducible output


def font(size: int):
    return ImageFont.load_default(size=size)


def cbc_pdf() -> bytes:
    rows = [
        ("Haemoglobin", "13.6", "g/dL", "12.0 - 15.5"),
        ("Total WBC Count", "14.8", "x10^3/uL", "4.0 - 11.0"),  # the one abnormal value (high)
        ("Neutrophils", "68", "%", "40 - 75"),
        ("Lymphocytes", "24", "%", "20 - 45"),
        ("Platelet Count", "265", "x10^3/uL", "150 - 410"),
        ("ESR", "12", "mm/hr", "0 - 20"),
    ]
    doc = fitz.open()
    page = doc.new_page(width=595, height=842)
    y = 60
    page.insert_text((50, y), "SUNRISE DIAGNOSTICS (FICTIONAL DEMO LAB)", fontsize=15, fontname="hebo")
    y += 22
    page.insert_text((50, y), "Demo document - not a real patient or laboratory", fontsize=9, color=(0.4, 0.4, 0.4))
    y += 30
    for line in ("Patient: Rohan Kulkarni (demo)    Age/Sex: 34 / M",
                 "Sample: EDTA blood    Collected: 18 Dec 2026    Reported: 18 Dec 2026",
                 "Referred by: MediMind ENT Clinic (demo)"):
        page.insert_text((50, y), line, fontsize=10)
        y += 16
    y += 18
    page.insert_text((50, y), "COMPLETE BLOOD COUNT", fontsize=12, fontname="hebo")
    y += 22
    page.insert_text((50, y), f"{'Test':<20}{'Result':<9}{'Unit':<11}Reference range", fontsize=10, fontname="cobo")
    y += 18
    for name, value, unit, ref in rows:
        # One string per row (monospace), so the text layer reads "name value unit range" on one line.
        page.insert_text((50, y), f"{name:<20}{value:<9}{unit:<11}{ref}", fontsize=10, fontname="cour")
        y += 18
    y += 20
    page.insert_text((50, y), "Comment: Leucocytosis. Correlate clinically.", fontsize=10)
    page.insert_text((50, 800), "Values outside the reference range are for clinician review.", fontsize=8, color=(0.4, 0.4, 0.4))
    data = doc.tobytes(garbage=3, deflate=True)
    doc.close()
    return data


def _paper(w: int, h: int, tone: int = 245) -> Image.Image:
    return Image.new("RGB", (w, h), (tone, tone, tone - 5))


def _noise(img: Image.Image, amount: int) -> Image.Image:
    px = img.load()
    for _ in range(img.width * img.height // 120):
        x, y = random.randrange(img.width), random.randrange(img.height)
        v = max(0, min(255, px[x, y][0] + random.randint(-amount, amount)))
        px[x, y] = (v, v, v)
    return img


def audiogram_png() -> bytes:
    img = _paper(1240, 1754)  # A4 at 150 dpi
    d = ImageDraw.Draw(img)
    ink = (35, 35, 35)
    lines = [
        ("CLEARSOUND HEARING CENTRE (FICTIONAL DEMO)", 38),
        ("Pure Tone Audiometry Report - demo document", 30),
        ("", 20),
        ("Patient: Kavya Nair (demo)   Age: 52   Date: 16 Dec 2026", 30),
        ("", 20),
        ("Frequency (Hz)    500   1000   2000   4000   8000", 30),
        ("Right ear AC dB    20     25     30     45     55", 30),
        ("Left ear AC dB     15     20     20     25     30", 30),
        ("", 20),
        ("Right ear PTA 25 dB HL", 30),
        ("Left ear PTA 18 dB HL", 30),
        ("", 20),
        ("Impression: mild high-frequency sensorineural", 30),
        ("hearing loss, right ear. Left ear within normal limits.", 30),
    ]
    y = 120
    for text, size in lines:
        if text:
            d.text((110, y), text, fill=ink, font=font(size))
        y += size + 22
    d.rectangle((100, 100, 1140, y + 30), outline=(90, 90, 90), width=3)
    img = img.convert("L").filter(ImageFilter.GaussianBlur(0.6))
    img = _noise(img.convert("RGB"), 25).convert("L")
    img = img.rotate(0.8, expand=False, fillcolor=245, resample=Image.BICUBIC)  # a slightly crooked scan
    out = OUT / "audiogram-scan.png"
    img.save(out, format="PNG", optimize=True)
    return out.read_bytes()


def lab_photo_jpg() -> bytes:
    slip = _paper(1100, 900, 238)
    d = ImageDraw.Draw(slip)
    ink = (30, 30, 40)
    lines = [
        ("GREENLEAF PATHOLOGY (FICTIONAL DEMO)", 40),
        ("Patient: Rohan Kulkarni (demo)  Date: 18 Dec 2026", 30),
        ("", 16),
        ("Test                Result   Unit    Reference", 30),
        ("Fasting Glucose     92       mg/dL   70 - 100", 30),
        ("CRP                 18.4     mg/L    0 - 5", 30),  # abnormal (high)
        ("Serum Creatinine    0.9      mg/dL   0.6 - 1.2", 30),
        ("", 16),
        ("Demo document - not a real patient", 26),
    ]
    y = 80
    for text, size in lines:
        if text:
            d.text((70, y), text, fill=ink, font=font(size))
        y += size + 26

    # Uneven light: brighter top-left, darker bottom-right.
    shade = Image.linear_gradient("L").resize(slip.size).rotate(45, expand=False, fillcolor=128)
    shade = shade.point(lambda v: 255 - v // 3)
    lit = Image.composite(slip, Image.new("RGB", slip.size, (150, 145, 135)), shade)

    # On a table, a little rotated, as a phone would take it.
    table = Image.new("RGB", (1400, 1200), (120, 95, 70))
    tilted = lit.rotate(-4, expand=True, fillcolor=(120, 95, 70), resample=Image.BICUBIC)
    table.paste(tilted, (90, 70))
    photo = table.filter(ImageFilter.GaussianBlur(0.8))
    out = OUT / "lab-photo.jpg"
    photo.save(out, format="JPEG", quality=78, optimize=True)
    return out.read_bytes()


def main() -> None:
    OUT.mkdir(parents=True, exist_ok=True)
    (OUT / "cbc-report.pdf").write_bytes(cbc_pdf())
    audiogram_png()
    lab_photo_jpg()
    for f in sorted(OUT.iterdir()):
        print(f"{f.name}: {f.stat().st_size // 1024} KB")


if __name__ == "__main__":
    main()
