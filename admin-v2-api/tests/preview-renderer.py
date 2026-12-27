"""Local structural checks using the application template only; no live archive or database."""
import io
from pathlib import Path
import sys
import unittest
from zipfile import ZipFile

BASE = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(BASE / 'preview'))
import renderer


class ContractPackageTests(unittest.TestCase):
    original = (BASE.parent / 'include/member/contracts/template.docx').read_bytes()

    def test_archive_unchanged(self):
        self.assertEqual(renderer.validate_and_prepare(self.original, b''), self.original)

    def test_substitution_preserves_styles_and_seal(self):
        with ZipFile(io.BytesIO(self.original)) as source:
            doc = source.read('word/document.xml').replace(b'</w:body>', b'<!-- local test --></w:body>')
            self.assertNotEqual(doc, source.read('word/document.xml'))
            output = renderer.validate_and_prepare(self.original, doc)
            with ZipFile(io.BytesIO(output)) as result:
                self.assertEqual(result.namelist(), source.namelist())
                for part in source.namelist():
                    self.assertEqual(result.read(part), doc if part == 'word/document.xml' else source.read(part))

    def test_unexpected_component_fails_before_conversion(self):
        data = io.BytesIO(self.original)
        with ZipFile(data, 'a') as package:
            package.writestr('word/unsupported.xml', '<unknown/>')
        with self.assertRaises(ValueError):
            renderer.validate_and_prepare(data.getvalue(), b'')


if __name__ == '__main__':
    unittest.main()
