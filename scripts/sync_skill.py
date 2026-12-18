"""Copy the portable contract into the standalone skill, or check it in CI."""
import argparse
from pathlib import Path

root = Path(__file__).resolve().parents[1]
skill = root / "skills/formstead"
files = {
    "references/hosting.md": "hosting.md",
    "examples/formstead.json": "examples/formstead.json",
    "references/formstead-form-v1.schema.json": "schemas/formstead-form-v1.schema.json",
    "references/submissions.md": "submissions.md",
}

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("--check", action="store_true")
args = parser.parse_args()
for target, source in files.items():
    expected = (root / "docs" / source).read_bytes()
    path = skill / target
    if args.check:
        if not path.is_file() or path.read_bytes() != expected:
            raise SystemExit(f"Stale {target}. Run python3 scripts/sync_skill.py")
    else:
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_bytes(expected)
