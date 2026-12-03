import re
from pathlib import Path

source = Path(__file__).resolve().parent.parent / "database" / "schema" / "legacy-pgsql.sql"
target = source.with_name("legacy-mysql.sql")
text = source.read_text(encoding="utf-8")

text = "\n".join(
    line for line in text.splitlines()
    if not line.startswith("-- CreateSchema")
    and not line.startswith("CREATE SCHEMA")
    and not line.startswith("CREATE TYPE")
)
text = re.sub(r"\bJSONB\b", "JSON", text)
text = re.sub(r"\bDOUBLE PRECISION\b", "DOUBLE", text)
text = re.sub(r"\bTIMESTAMP\(\d+\)", "DATETIME(3)", text)
text = re.sub(r"\bTIMESTAMP\b", "DATETIME(3)", text)
text = re.sub(r"\bBOOLEAN\b", "TINYINT(1)", text)
text = re.sub(r"\bINTEGER\b", "INT", text)

text = re.sub(r'"(Status|ContentType|Role)"', "VARCHAR(32)", text)

array_fields = re.compile(r'^\s*"([^"]+)"\s+TEXT\[\].*$')
json_array_defaults = re.compile(r"\bDEFAULT\s+ARRAY(?:\[\]|\[[^\]]*\])::TEXT\[\]")
lines = []
for line in text.splitlines():
    line = json_array_defaults.sub("", line)
    match = array_fields.match(line)
    if match:
        line = re.sub(r"\bTEXT\[\][^,]*", "JSON", line)
    lines.append(line)
text = "\n".join(lines)

lines = []
for line in text.splitlines():
    converted = re.sub(r'"([^"]+)"', lambda match: "`" + match.group(1).replace("`", "``") + "`", line)
    key_match = re.match(r'^\s*`([^`]+)`\s+(?:LONGTEXT|TEXT|JSON)', converted)
    if key_match:
        name = key_match.group(1)
        if name == "id" or name.endswith("Id") or name in {
            "email", "slug", "path", "sku", "amazonAsin", "url", "storageKey",
            "key", "intentKey", "canonicalUrl", "sourceId",
        }:
            converted = re.sub(r'\b(?:LONGTEXT|TEXT)\b', "VARCHAR(191)", converted, count=1)
    lines.append(converted)

text = "\n".join(lines)
text = re.sub(r"`(id|email|slug|path|sku|amazonAsin|url|storageKey|name|key|type|intentKey|canonicalUrl)`\s+LONGTEXT", r"`\1` VARCHAR(191)", text)
text = re.sub(r"\bTEXT\b", "LONGTEXT", text)
text = re.sub(r"DEFAULT\s+ARRAY\[[^\]]*\]::TEXT\[\]", "DEFAULT (JSON_ARRAY())", text)
text = text.replace("CREATE TABLE", "CREATE TABLE")
target.write_text("SET FOREIGN_KEY_CHECKS=0;\n" + text + "\nSET FOREIGN_KEY_CHECKS=1;\n", encoding="utf-8")
