#!/usr/bin/env bash
# Local-only credential scan. Tidak mengirim apa pun ke pihak ketiga.
# Output selalu redacted: path:line: CATEGORY <redacted>.

set -euo pipefail

cd "$(git rev-parse --show-toplevel)"

python3 - <<'PY'
import glob
import os
import re
import subprocess
import sys

PATTERNS = [
    ("DB_DSN", re.compile(r"(?i)(?:mysql|postgres|pgsql|sqlite):host=[^\s,;'\")\]]+")),
    ("MIDTRANS_KEY", re.compile(r"(?:SB-Mid-server-|SB-Mid-client-|Mid-server-|Mid-client-)[A-Za-z0-9_-]{6,}")),
    ("ASSIGNED_SECRET", re.compile(
        r"(?i)\b(?:api[_-]?key|secret|token|password|passwd|pwd|server[_-]?key|client[_-]?key|signature[_-]?secret|dsn)\b\s*[:=]\s*(?![=])(?P<value>['\"]?[^\s,;'\")\]}]+)"
    )),
    ("PROVIDER_TOKEN", re.compile(r"\b(?:sk-|gh[pousr]_|AKIA)[A-Za-z0-9_-]{12,}")),
]

SAFE_HINT = re.compile(
    r"(?i)(env\(|config\(|getenv\(|self::|\$|\bnull\b|\bfalse\b|\btrue\b|\?string|\(string|\(int|\(bool|\(array|"
    r"<redacted>|<placeholder>|example|changeme|dummy|unit[-_]?test|xxx+|your[_-]?|secret:|secrets:|--secret|cloud )"
)

SKIP_PREFIXES = ("vendor/", "node_modules/", ".agents/", ".claude/")


def is_false_positive(name: str, match: re.Match[str], line: str) -> bool:
    if SAFE_HINT.search(match.group(0)):
        return True
    if name == "ASSIGNED_SECRET":
        value = match.group("value").strip().strip("'\"")
        return bool(SAFE_HINT.search(value)) or value.startswith(("$", "[", "env(", "config(", "getenv(", "filter_var("))
    return False


def scan(path: str, text: str) -> list[str]:
    found = []
    for number, line in enumerate(text.splitlines(), 1):
        categories = []
        for name, pattern in PATTERNS:
            match = pattern.search(line)
            if match and not is_false_positive(name, match, line):
                categories.append(name)
        if categories:
            found.append(f"{path}:{number}: {','.join(categories)} <redacted>")
    return found


try:
    tracked = subprocess.check_output(
        ["git", "ls-files", "-co", "--exclude-standard"], text=True
    ).splitlines()
except subprocess.CalledProcessError as error:
    print(f"CREDENTIAL_SCAN: ERROR {type(error).__name__} <redacted>")
    sys.exit(2)

blocking: list[str] = []
for path in tracked:
    if not path or path.startswith(SKIP_PREFIXES):
        continue
    try:
        with open(path, "rb") as handle:
            raw = handle.read()
    except OSError:
        continue
    try:
        text = raw.decode("utf-8")
    except UnicodeDecodeError:
        continue
    blocking.extend(scan(path, text))

for path in sorted(glob.glob(".env*")):
    if path == ".env.example" or not os.path.isfile(path):
        continue
    with open(path, "rb") as handle:
        raw = handle.read()
    try:
        text = raw.decode("utf-8")
    except UnicodeDecodeError:
        continue
    for finding in scan(path, text):
        print("[INFO] " + finding)

if blocking:
    print("CREDENTIAL_SCAN: FAIL")
    for finding in blocking:
        print(finding)
    sys.exit(1)

print("CREDENTIAL_SCAN: PASS")
PY
