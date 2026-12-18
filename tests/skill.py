"""Test the standalone distribution without a sibling checkout or network."""
import json
from pathlib import Path
import re
import shutil
import tempfile
import unittest

source = Path(__file__).resolve().parents[1] / "skills/formstead"


class StandaloneSkill(unittest.TestCase):
    def test_isolated_copy(self):
        with tempfile.TemporaryDirectory() as tmp:
            skill = Path(tmp) / "formstead"
            shutil.copytree(source, skill, symlinks=True)
            entry = (skill / "SKILL.md").read_text(encoding="utf-8")
            metadata = entry.split("---", 2)[1]
            self.assertIn("name: formstead\n", metadata)
            self.assertRegex(metadata, r"description: .+")
            self.assertIn("](references/hosting.md)", entry)
            for path in skill.rglob("*"):
                self.assertFalse(path.is_symlink(), path)
                if path.suffix != ".md":
                    continue
                for link in re.findall(r"\]\(([^)]+)\)", path.read_text(encoding="utf-8")):
                    if link.startswith("https://"):
                        continue
                    target = (path.parent / link.split("#")[0]).resolve()
                    self.assertTrue(target.is_relative_to(skill.resolve()) and target.is_file(), link)
            schema = json.loads((skill / "references/formstead-form-v1.schema.json").read_bytes())
            example = json.loads((skill / "examples/formstead.json").read_bytes())
            self.assertEqual(example["schemaVersion"], schema["properties"]["schemaVersion"]["const"])
            self.assertEqual(set(example), set(schema["required"]))
            self.assertTrue(example["fields"])
            for field in example["fields"]:
                self.assertEqual(set(field), set(schema["properties"]["fields"]["items"]["required"]))


if __name__ == "__main__":
    unittest.main()
