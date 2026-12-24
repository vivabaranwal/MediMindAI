"""Turn a strict Pydantic output model into a JSON schema Gemini accepts.

Gemini's structured output takes an OpenAPI-style subset of JSON Schema: no `$ref`/`$defs`, no
`additionalProperties`, no `default`/`title`, one `type` per node, nullability as `nullable: true`,
and enums of strings. Pydantic emits all of those, so we rewrite the schema here and test the result
for every output model (tests/test_gemini.py). The Pydantic model is still used to validate the
answer, so the contract is unchanged.
"""

from typing import Any

from pydantic import BaseModel

# Keywords kept in the schema sent to Gemini. Anything else is dropped.
GEMINI_ALLOWED_KEYWORDS = frozenset({
    "type", "format", "description", "nullable", "enum", "properties", "required", "items",
    "minItems", "maxItems", "minimum", "maximum", "propertyOrdering",
})
GEMINI_TYPES = frozenset({"string", "number", "integer", "boolean", "array", "object"})


def _resolve(node: Any, defs: dict[str, Any], depth: int = 0) -> Any:
    if depth > 32:
        raise ValueError("schema is too deep or recursive; Gemini does not accept recursive schemas")
    if isinstance(node, list):
        return [_resolve(n, defs, depth + 1) for n in node]
    if not isinstance(node, dict):
        return node

    if "$ref" in node:
        name = node["$ref"].split("/")[-1]
        merged = {**defs[name], **{k: v for k, v in node.items() if k != "$ref"}}
        return _resolve(merged, defs, depth + 1)

    # Optional[X]  ->  X + nullable
    for key in ("anyOf", "oneOf"):
        if key in node:
            options = [o for o in node[key] if o.get("type") != "null"]
            nullable = len(options) != len(node[key])
            if len(options) != 1:
                raise ValueError("unions other than Optional[X] are not supported for Gemini output schemas")
            rest = {k: v for k, v in node.items() if k != key}
            out = _resolve({**options[0], **rest}, defs, depth + 1)
            if nullable:
                out["nullable"] = True
            return out

    out: dict[str, Any] = {}
    for key, value in node.items():
        if key not in GEMINI_ALLOWED_KEYWORDS:
            continue
        if key == "properties":
            out[key] = {name: _resolve(prop, defs, depth + 1) for name, prop in value.items()}
            out["propertyOrdering"] = list(value)
        elif key == "items":
            out[key] = _resolve(value, defs, depth + 1)
        elif key == "enum":
            out[key] = [str(v) for v in value]
        else:
            out[key] = value

    if "enum" in out:
        out["type"] = "string"
    if out.get("type") == "object" and "properties" in out:
        # Every field is required, exactly as in OpenAI strict mode: the model must answer each one.
        out["required"] = list(out["properties"])
    return out


def gemini_schema(model: type[BaseModel]) -> dict[str, Any]:
    raw = model.model_json_schema()
    defs = raw.pop("$defs", {})
    return _resolve(raw, defs)
