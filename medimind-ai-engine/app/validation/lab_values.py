"""Cross-check model-assigned lab flags against the numbers printed on the report."""

import re

from app.schemas.documents import LabValue

_NUM = r"[-+]?\d+(?:\.\d+)?"
_RANGE = re.compile(rf"^\s*({_NUM})\s*(?:-|–|—|to)\s*({_NUM})")
_LT = re.compile(rf"^\s*(?:<|<=|≤|up to|below)\s*({_NUM})", re.I)
_GT = re.compile(rf"^\s*(?:>|>=|≥|above)\s*({_NUM})", re.I)


def _to_float(text: str) -> float | None:
    m = re.search(_NUM, text.replace(",", ""))
    return float(m.group()) if m else None


def reconcile_flag(item: LabValue) -> LabValue:
    """If both the value and a parseable reference range exist, the arithmetic wins over
    the model's label. 'critical' from the model is preserved (the report may state it)."""
    if not item.reference_range or item.flag == "critical":
        return item
    value = _to_float(item.value)
    if value is None:
        return item

    computed: str | None = None
    if m := _RANGE.match(item.reference_range):
        low, high = float(m.group(1)), float(m.group(2))
        computed = "low" if value < low else "high" if value > high else "normal"
    elif m := _LT.match(item.reference_range):
        computed = "normal" if value <= float(m.group(1)) else "high"
    elif m := _GT.match(item.reference_range):
        computed = "normal" if value >= float(m.group(1)) else "low"

    if computed and computed != item.flag:
        return item.model_copy(update={"flag": computed})
    return item


# --------------------------------------------------------------------------------------------
# Deterministic parsing of the extracted text. A value is only flagged against a reference range
# that is actually printed on the report: we never supply a "normal range" of our own.

_DASH = r"(?:-|–|—|to)"
_RANGE_TEXT = rf"(?:{_NUM}\s*{_DASH}\s*{_NUM}|(?:<=|>=|<|>|≤|≥)\s*{_NUM})"
_UNIT = r"(?:10\^\d+/[A-Za-zµμ]+|(?!ref)[A-Za-z%µμ][^\s(\[\]]*)"
_LINE_VALUE = re.compile(
    rf"\b(?P<name>[A-Za-z][A-Za-z ()%/\-,]{{1,40}}?)\s*[:=]?\s+(?P<value>{_NUM})\s*(?P<unit>{_UNIT})?"
    rf"\s*[(\[]?\s*(?:(?:ref(?:erence)?\.?|normal|range|interval|biological)\s*(?:range|interval)?\s*[:\-]?\s*)?"
    rf"(?P<range>{_RANGE_TEXT})",
    re.I,
)


def normalise(text: str) -> str:
    """Lower-case, unify dashes, drop whitespace: '12.0 – 16.0' and '12.0-16.0' compare equal."""
    return re.sub(r"\s+", "", text.lower().replace("–", "-").replace("—", "-").replace(" to ", "-"))


def range_is_printed(reference_range: str, document_text: str) -> bool:
    return normalise(reference_range) in normalise(document_text)


def parse_lab_values(pages: list[tuple[int, str]]) -> list[tuple[int, LabValue]]:
    """Find `name value [unit] range` rows in each page's text. Returns (page, value) pairs with the
    flag computed from the printed range."""
    found: list[tuple[int, LabValue]] = []
    for page, text in pages:
        for line in text.splitlines():
            for m in _LINE_VALUE.finditer(line):
                name = re.sub(r"\s+", " ", m.group("name")).strip(" -,:")
                if len(name) < 2 or name.lower() in {"page", "age", "date", "sample", "ref", "reference"}:
                    continue
                unit = m.group("unit")
                item = LabValue(name=name, value=m.group("value"), unit=unit or None,
                                reference_range=m.group("range").strip(), flag="unknown")
                found.append((page, reconcile_flag(item)))
    return found


def page_of(value: LabValue, pages: list[tuple[int, str]]) -> int | None:
    """The page on which a value's name and number both appear."""
    name = value.name.lower()
    for page, text in pages:
        lower = text.lower()
        if name in lower and value.value in text:
            return page
    for page, text in pages:
        if value.value in text:
            return page
    return None
