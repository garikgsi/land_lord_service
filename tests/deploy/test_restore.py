import hashlib
import json
import os
from pathlib import Path
import runpy
import shutil
import subprocess as sp
import tempfile
import unittest
from unittest.mock import patch


class RestoreTest(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.root = Path(directory.name)
        src = Path(__file__).resolve().parents[2] / "bin"
        b = runpy.run_path(str(src/"lls-backup"))
        self.backup = b["create_archive"].__globals__
        self.api = {"__name__": "restore_test"}
        code = (src/"restore.sh").read_text().split("<<'PY'\n", 1)[1].rsplit("\nPY",1)[0]
        exec(compile(code, "restore.sh", "exec"), self.api)
        self.snap = self.root/"snapshot"
        self.snap.mkdir()

    def test_preview_cannot_replace_production(self):
        for project in ("lls-preview", "landlordservice-prod"):
            (self.root/"PREVIEW_ONLY").touch()
            with self.assertRaisesRegex(SystemExit, "preview"):
                self.api["apply"](self.root, {"project":project}, {})

    @unittest.skipUnless(hasattr(hashlib, "file_digest"), "Restore targets Debian 13 with Python 3.11+")
    def test_incomplete_or_extra_file(self):
        for n in ("LLS.tar.zst.enc", "images.tar.zst.enc", "snapshot.json", "restore.sh"):
            (self.snap/n).write_text("value")
        self.backup["seal"](self.snap)
        self.api["verify"](self.snap)
        p = self.snap/"unexpected"
        p.touch()
        with self.assertRaises(SystemExit):
            self.api["verify"](self.snap)
        p.unlink()
        (self.snap/"images.tar.zst.enc").unlink()
        with self.assertRaises(SystemExit):
            self.api["verify"](self.snap)

    @unittest.skipUnless(shutil.which("zstd") and shutil.which("openssl") and
                         os.uname().sysname == "Linux" and hasattr(hashlib, "file_digest"),
                         "Debian integration test")
    def test_encrypted_roundtrip(self):
        cert = self.root/"test.crt"
        key = self.root/"test.key"
        sp.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
                "-subj", "/CN=LLS-test", "-keyout", key, "-out", cert],
               check=True, stderr=sp.DEVNULL)
        folder = self.root/"payload"
        (folder/"release/bin").mkdir(parents=True)
        (folder/"release/var/production/postgresql").mkdir(parents=True)
        (folder/"release/bin/deploy").write_text("deploy")
        (self.snap/"scripts").mkdir()
        for n in ("lls-backup", "restore.sh", "publish.sh", "deploy"):
            (self.snap/"scripts"/n).write_text(n)
        (self.snap/"restore.sh").write_text("restore.sh")
        for n in ("settings.cms", "database.dump"):
            (self.snap/n).write_text("fixture")
        files = {}
        for n in self.backup["SERVICES"]:
            (self.snap/n).mkdir()
            (self.snap/n/"Договор 1").write_bytes(os.urandom(16384))
            files[n] = 1
        images = self.snap/"images.tar.zst.enc"
        info = dict(project="lls-preview", format=2, images={"database":"test"}, files=files)
        with patch.dict(self.backup, CERT=cert, clean_cluster=lambda *args: None):
            self.backup["encrypt_stream"](["tar","-C",str(folder),"-cf","-","."],images)
            info["image_sha256"] = hashlib.sha256(images.read_bytes()).hexdigest()
            self.backup["create_archive"]("preview",self.snap,folder,info)
        (self.snap/"snapshot.json").write_text(json.dumps(info))
        self.backup["seal"](self.snap)
        self.api["verify"](self.snap)
        work = self.root/"stage"
        work.mkdir()
        out, meta = self.api["unpack"](self.snap,key,work)
        self.assertEqual(info,meta)
        self.assertFalse((out/key.name).exists())
        self.assertEqual("publish.sh",(out/"scripts/publish.sh").read_text())
        self.assertEqual((self.snap/"avatars/Договор 1").read_bytes(),
                         (out/"release/var/production/avatars/Договор 1").read_bytes())
        c = self.snap/"LLS.tar.zst.enc"
        bad = bytearray(c.read_bytes())
        bad[len(bad)//2] ^= 1
        c.write_bytes(bad)
        self.backup["seal"](self.snap)
        with self.assertRaises(sp.CalledProcessError):
            self.api["decrypt"](c,key,work/"bad")


if __name__ == "__main__":
    unittest.main()

