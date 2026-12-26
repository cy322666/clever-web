import hashlib
import importlib.util
import io
import tarfile
import tempfile
import unittest
import zipfile
from pathlib import Path
from unittest.mock import patch

source = Path(__file__).resolve().parents[3] / "ops/deploy/ci-release.py"
spec = importlib.util.spec_from_file_location("ci_release", source)
release = importlib.util.module_from_spec(spec)
spec.loader.exec_module(release)


class ReleaseArtifactTest(unittest.TestCase):
    def setUp(self):
        self.sha = "a" * 40
        self.run = {"path": release.WORKFLOW, "head_sha": self.sha, "head_branch": "master",
                    "event": "push", "status": "in_progress", "head_repository": {"full_name": release.REPO}}
        self.artifact = {"id": 12, "name": "clever-release-" + self.sha, "expired": False}

    def select(self, conclusion="success"):
        jobs = {"jobs": [{"name": "Run Tests", "conclusion": conclusion}]}
        with patch.object(release, "metadata", side_effect=[self.run, jobs, {"artifacts": [self.artifact]}]):
            return release.tested_artifact("101", self.sha, "master", "test")

    def test_selects_tested_release(self):
        self.assertEqual(self.select(), self.artifact)

    def test_requires_successful_tests_and_matching_commit(self):
        with self.assertRaisesRegex(ValueError, "test job"):
            self.select("failure")
        self.run["head_sha"] = "b" * 40
        with self.assertRaisesRegex(ValueError, "commit"):
            self.select()

    def test_verifies_digest_before_installing_assets(self):
        file = "application/public/build/manifest.json"
        packed = io.BytesIO()
        with tarfile.open(fileobj=packed, mode="w:gz") as tar:
            info = tarfile.TarInfo(file)
            info.size = 2
            tar.addfile(info, io.BytesIO(b"{}"))
        archive = io.BytesIO()
        with zipfile.ZipFile(archive, "w") as zip_file:
            zip_file.writestr("clever-release.tar.gz", packed.getvalue())
        raw = archive.getvalue()
        for digest, valid in [(hashlib.sha256(raw).hexdigest(), True), ("0" * 64, False)]:
            self.artifact["digest"] = "sha256:" + digest
            with tempfile.TemporaryDirectory() as temp, patch.object(release, "github", return_value=io.BytesIO(raw)):
                stage = Path(temp)
                if valid:
                    release.fetch_build(self.artifact, "test", stage)
                    self.assertEqual((stage / file).read_bytes(), b"{}")
                else:
                    with self.assertRaisesRegex(ValueError, "digest"):
                        release.fetch_build(self.artifact, "test", stage)
                    self.assertFalse((stage / file).exists())
