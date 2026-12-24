"""File validation and text extraction.

PDFs: use the embedded text layer when a page has real text; otherwise render that page at OCR_DPI
(300) and OCR it. Pages are processed one at a time so memory stays flat on a 512 MB host.
Images (PNG, JPEG, WEBP, TIFF): OCR. The file type is decided from the bytes, never from the
filename or the client-declared MIME type. Nothing embedded in a PDF (scripts, attachments, links)
is ever executed or followed: only text and pixels are read.
"""

import io
import math
from dataclasses import dataclass

import pymupdf as fitz  # PyMuPDF
from PIL import Image, ImageSequence, UnidentifiedImageError

from app.core.config import Settings
from app.core.errors import FileRejected, FileTooLarge, OcrError, UnsupportedFileType
from app.documents.ocr import OcrEngine


@dataclass(frozen=True)
class PageText:
    number: int  # 1-based
    text: str
    ocr: bool
    low_confidence: bool
    confidence: float | None = None  # OCR mean word confidence (0-100); None for a text layer


@dataclass(frozen=True)
class ExtractedDocument:
    pages: list[PageText]
    kind: str = "pdf"

    @property
    def ocr_pages(self) -> int:
        return sum(1 for p in self.pages if p.ocr)

    @property
    def characters(self) -> int:
        return sum(len(p.text) for p in self.pages)

    @property
    def low_confidence_pages(self) -> list[int]:
        return [p.number for p in self.pages if p.low_confidence]

    @property
    def average_confidence(self) -> float | None:
        """Mean OCR confidence over OCR'd pages (None when nothing needed OCR)."""
        values = [p.confidence for p in self.pages if p.ocr and p.confidence is not None]
        return round(sum(values) / len(values), 1) if values else None


def sniff_type(data: bytes) -> str:
    if data.startswith(b"%PDF-"):
        return "pdf"
    if data.startswith(b"\x89PNG\r\n\x1a\n"):
        return "png"
    if data.startswith(b"\xff\xd8\xff"):
        return "jpeg"
    if len(data) >= 12 and data[:4] == b"RIFF" and data[8:12] == b"WEBP":
        return "webp"
    if data.startswith((b"II*\x00", b"MM\x00*")):
        return "tiff"
    raise UnsupportedFileType("Only PDF, JPEG, PNG, WEBP and TIFF files are accepted.")


class DocumentExtractor:
    def __init__(self, settings: Settings, ocr: OcrEngine):
        self._s = settings
        self._ocr = ocr
        Image.MAX_IMAGE_PIXELS = settings.MAX_IMAGE_PIXELS  # decompression-bomb guard

    def extract(self, data: bytes) -> ExtractedDocument:
        if len(data) == 0:
            raise FileRejected("The file is empty.")
        if len(data) > self._s.MAX_UPLOAD_BYTES:
            raise FileTooLarge()

        kind = sniff_type(data)
        pages = self._from_pdf(data) if kind == "pdf" else self._from_image(data)

        if sum(len(p.text.strip()) for p in pages) < self._s.MIN_TEXT_CHARS_PER_PAGE:
            raise OcrError("No readable text was found in the document (the scan may be too blurred or dark).")
        return ExtractedDocument(pages=pages, kind=kind)

    def _ocr_page(self, number: int, image_bytes: bytes, fallback_text: str = "") -> PageText:
        result = self._ocr.recognize(image_bytes)
        ocr_text = result.text.strip()
        # Keep whichever source produced more text (a short text layer may be real, e.g. a stamp).
        use_ocr = len(ocr_text) > len(fallback_text)
        best = ocr_text if use_ocr else fallback_text
        confidence = result.confidence if use_ocr else None
        low = len(best) < self._s.MIN_TEXT_CHARS_PER_PAGE or (
            use_ocr and (confidence is None or confidence < self._s.OCR_LOW_CONFIDENCE)
        )
        return PageText(number, best, ocr=use_ocr, low_confidence=low, confidence=confidence)

    # ------------------------------------------------------------------ pdf

    def _render_matrix(self, page) -> "fitz.Matrix":
        scale = self._s.OCR_DPI / 72.0
        width, height = page.rect.width * scale, page.rect.height * scale
        if width * height > self._s.MAX_RENDER_PIXELS:  # an oversized page must not exhaust memory
            scale *= math.sqrt(self._s.MAX_RENDER_PIXELS / (width * height))
        return fitz.Matrix(scale, scale)

    def _from_pdf(self, data: bytes) -> list[PageText]:
        try:
            doc = fitz.open(stream=data, filetype="pdf")
        except Exception as exc:
            raise FileRejected("The PDF is corrupt or unreadable.") from exc

        with doc:
            if doc.needs_pass or doc.is_encrypted:
                raise FileRejected("Password-protected or encrypted PDFs are not supported.")
            if doc.page_count == 0:
                raise FileRejected("The PDF has no pages.")
            if doc.page_count > self._s.MAX_PDF_PAGES:
                raise FileRejected(f"The PDF has more than {self._s.MAX_PDF_PAGES} pages.")

            out: list[PageText] = []
            try:
                for index in range(doc.page_count):
                    page = doc.load_page(index)
                    text = page.get_text("text").strip()
                    if len(text) >= self._s.MIN_TEXT_CHARS_PER_PAGE:
                        out.append(PageText(index + 1, text, ocr=False, low_confidence=False))
                        continue
                    pix = page.get_pixmap(matrix=self._render_matrix(page), colorspace=fitz.csGRAY)
                    png = pix.tobytes("png")
                    del pix  # free the bitmap before the next page
                    out.append(self._ocr_page(index + 1, png, fallback_text=text))
            except (FileRejected, OcrError):
                raise
            except RuntimeError as exc:  # PyMuPDF raises RuntimeError subclasses for broken page trees
                raise FileRejected("The PDF is corrupt or unreadable.") from exc
            return out

    # --------------------------------------------------------------- images

    def _from_image(self, data: bytes) -> list[PageText]:
        out: list[PageText] = []
        try:
            with Image.open(io.BytesIO(data)) as img:
                img.verify()  # structural check before decoding pixels
            with Image.open(io.BytesIO(data)) as img:
                if img.width * img.height > self._s.MAX_IMAGE_PIXELS:
                    raise FileRejected("The image has too many pixels.")
                exif = img.getexif()
                for index, frame in enumerate(ImageSequence.Iterator(img), start=1):
                    if index > self._s.MAX_PDF_PAGES:
                        raise FileRejected(f"The image has more than {self._s.MAX_PDF_PAGES} frames.")
                    buf = io.BytesIO()
                    page = frame.convert("RGB")
                    # Keep the EXIF orientation so the OCR step can auto-rotate phone photos.
                    page.save(buf, format="PNG", exif=exif) if index == 1 and exif else page.save(buf, format="PNG")
                    out.append(self._ocr_page(index, buf.getvalue()))  # one frame in memory at a time
        except (UnidentifiedImageError, OSError, SyntaxError, Image.DecompressionBombError) as exc:
            raise FileRejected("The image is corrupt, unreadable or too large.") from exc
        return out
