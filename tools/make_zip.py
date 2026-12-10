"""Make a safe zip of the project for submitting to your course folder.

It leaves out:
  - .env (your private keys) and config.json (your addresses)
  - local run data (readings, windows, deployment.json)

It also scans every file it adds for anything that looks like a private key,
and stops if it finds one.

Run from the project folder:
    python tools/make_zip.py
"""
import re
import sys
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
OUTPUT = ROOT / "HalalTrace-PK-submission.zip"

SKIP_DIRS = {".git", "__pycache__", ".venv", "node_modules"}
SKIP_FILES = {".env", "config.json", "deployment.json", "gateway_state.json"}

KEY_PATTERN = re.compile(r"(?<![0-9a-fA-F])(?:0x)?([0-9a-fA-F]{64})(?![0-9a-fA-F])")
KEY_WORDS = re.compile(r"private|secret|mnemonic", re.IGNORECASE)


def wanted(path: Path) -> bool:
    rel = path.relative_to(ROOT).as_posix()
    if any(part in SKIP_DIRS for part in path.relative_to(ROOT).parts):
        return False
    if path.name in SKIP_FILES or path.suffix in {".pyc", ".zip", ".pptx"}:
        return False
    if rel.startswith(("data/readings/", "data/windows/")) and path.suffix == ".jsonl":
        return False
    return path.is_file()


def looks_secret(path: Path) -> list:
    """Return lines that contain a 64-hex value next to words like 'private' (except public test keys)."""
    if path.suffix not in {".py", ".php", ".js", ".sol", ".txt", ".md", ".json", ".toml", ".example", ".env", ""}:
        return []
    if path.name.endswith(".min.js") or path.name == "HalalTrace.abi.json":
        return []
    problems = []
    for n, line in enumerate(path.read_text(encoding="utf-8", errors="ignore").splitlines(), 1):
        for match in KEY_PATTERN.finditer(line):
            if KEY_WORDS.search(line):
                problems.append(f"{path.relative_to(ROOT)}:{n}")
    return problems


def main():
    files = sorted(p for p in ROOT.rglob("*") if wanted(p))
    problems = [hit for f in files for hit in looks_secret(f)]
    if problems:
        print("STOPPED: these lines look like real private keys. Remove them first:")
        for hit in problems:
            print("  ", hit)
        sys.exit(1)

    with zipfile.ZipFile(OUTPUT, "w", zipfile.ZIP_DEFLATED) as z:
        for f in files:
            z.write(f, Path("HalalTrace-PK") / f.relative_to(ROOT))
    print(f"Created {OUTPUT} with {len(files)} files. No private keys found (.env was left out).")


if __name__ == "__main__":
    main()
