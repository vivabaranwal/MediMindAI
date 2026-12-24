"""Local OCR with Tesseract. Scanned reports never leave the service boundary.

Each page image is pre-processed before recognition:
  1. EXIF auto-rotate (phone photos are often stored sideways with an orientation tag),
  2. grayscale,
  3. Tesseract OSD (orientation and script detection) to fix 90/180/270 degree rotations.
Recognition uses `image_to_data`, so we get the words *and* their confidences in one pass.
"""

import io
from dataclasses import dataclass
from typing import Protocol

import pytesseract
from PIL import Image, ImageOps

from app.core.errors import OcrError, OcrUnavailable
from app.core.logging import get_logger

log = get_logger("ocr")


@dataclass(frozen=True)
class OcrResult:
    text: str
    confidence: float | None  # mean word confidence 0-100; None when no word was recognised
    rotation: int = 0  # degrees the page was turned before recognition


class OcrEngine(Protocol):
    def recognize(self, image_bytes: bytes) -> OcrResult: ...

    def is_available(self) -> bool: ...


def prepare_image(img: Image.Image) -> Image.Image:
    """EXIF orientation + grayscale. Pure Pillow, so it is tested without Tesseract."""
    img = ImageOps.exif_transpose(img) or img
    return img.convert("L")


def text_from_data(data: dict) -> OcrResult:
    """Rebuild lines from Tesseract's word table and average the word confidences."""
    lines: dict[tuple, list[str]] = {}
    confidences: list[float] = []
    for i, word in enumerate(data.get("text", [])):
        word = (word or "").strip()
        try:
            conf = float(data["conf"][i])
        except (KeyError, IndexError, TypeError, ValueError):
            conf = -1.0
        if not word or conf < 0:
            continue
        key = (data["block_num"][i], data["par_num"][i], data["line_num"][i])
        lines.setdefault(key, []).append(word)
        confidences.append(conf)
    text = "\n".join(" ".join(words) for _, words in sorted(lines.items()))
    mean = round(sum(confidences) / len(confidences), 1) if confidences else None
    return OcrResult(text=text, confidence=mean)


class TesseractOcr:
    def __init__(self, languages: str):
        self._languages = languages

    def is_available(self) -> bool:
        try:
            installed = set(pytesseract.get_languages(config=""))
        except Exception:
            return False
        return all(lang in installed for lang in self._languages.split("+"))

    def _orientation(self, img: Image.Image) -> int:
        try:
            osd = pytesseract.image_to_osd(img, output_type=pytesseract.Output.DICT)
            rotate = int(osd.get("rotate", 0)) % 360
            if float(osd.get("orientation_conf", 0)) < 1.0:
                return 0  # too little text to be sure: leave the page as it is
            return rotate
        except pytesseract.TesseractNotFoundError:
            raise
        except Exception:
            return 0  # OSD fails on pages with little text; recognition still runs

    def recognize(self, image_bytes: bytes) -> OcrResult:
        try:
            with Image.open(io.BytesIO(image_bytes)) as raw:
                img = prepare_image(raw)
            rotation = self._orientation(img)
            if rotation:
                img = img.rotate(-rotation, expand=True)  # OSD reports clockwise degrees; PIL turns counter-clockwise
            data = pytesseract.image_to_data(img, lang=self._languages, output_type=pytesseract.Output.DICT)
        except pytesseract.TesseractNotFoundError as exc:
            raise OcrUnavailable("Tesseract is not installed on this host.") from exc
        except pytesseract.TesseractError as exc:
            raise OcrError("OCR failed on a page (check installed language packs).") from exc
        result = text_from_data(data)
        log.info("ocr_page", extra={"chars": len(result.text), "confidence": result.confidence, "rotation": rotation})
        return OcrResult(text=result.text, confidence=result.confidence, rotation=rotation)
