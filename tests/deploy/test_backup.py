import io
import runpy
import tarfile
import tempfile
import unittest
from pathlib import Path


class BackupTest(unittest.TestCase):
    def setUp(self):
        self.api = runpy.run_path(str(Path(__file__).resolve().parents[2] / "bin/lls-backup"))
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)

    def test_change_same_size_and_extra_file(self):
        p = self.root / "file"
        p.write_bytes(b"aa")
        self.api["seal"](self.root)
        self.api["check"](self.root)
        p.write_bytes(b"bb")
        with self.assertRaises(ValueError):
            self.api["check"](self.root)
        p.write_bytes(b"aa")
        (self.root / "extra").touch()
        with self.assertRaises(ValueError):
            self.api["check"](self.root)

    def test_missing_file(self):
        p = self.root / "file"
        p.touch()
        self.api["seal"](self.root)
        p.unlink()
        with self.assertRaises(ValueError):
            self.api["check"](self.root)

    def test_archive_rejects_escape_and_symlinks(self):
        for name, kind in [("../other", tarfile.REGTYPE), ("/tmp/forbidden", tarfile.REGTYPE),
                           ("link", tarfile.SYMTYPE), ("line\nbreak", tarfile.REGTYPE)]:
            data = io.BytesIO()
            with tarfile.open(fileobj=data, mode="w") as t:
                info = tarfile.TarInfo(name)
                info.type = kind
                t.addfile(info)
            data.seek(0)
            with self.assertRaises(ValueError):
                self.api["read_files"](data, self.root)

    def test_tar_roundtrip(self):
        data = io.BytesIO()
        with tarfile.open(fileobj=data, mode="w") as t:
            info = tarfile.TarInfo("./договор 1.pdf")
            info.size = 3
            t.addfile(info, io.BytesIO(b"abc"))
        data.seek(0)
        files = self.api["read_files"](data, self.root)
        data.seek(0)
        self.assertEqual(self.api["read_files"](data, None), files)
        self.assertEqual((self.root / "договор 1.pdf").read_bytes(), b"abc")


    def test_resume_on_error(self):
        from unittest.mock import patch
        scope = self.api["maintenance"].__wrapped__.__globals__
        with patch.dict(scope, STATE=self.root / "restart.json"), \
             patch.dict(scope, docker=lambda *args: "c" * 64), \
             patch.dict(scope, resume=lambda: (self.root / "restarted").touch()):
            with self.assertRaises(OSError):
                with self.api["maintenance"]("production", {"nginx": "a" * 64, "php": "b" * 64, "database": "d" * 64}):
                    raise OSError("dump failed")
            self.assertTrue((self.root / "restarted").exists())

    def test_rotation(self):
        from unittest.mock import patch
        from types import SimpleNamespace
        import os
        rotate = self.api["permissions_and_rotate"]
        ready = self.root / "ready"
        ready.mkdir()
        (ready / "unrelated").mkdir()
        with patch.object(rotate.__globals__["grp"], "getgrnam", return_value=SimpleNamespace(gr_gid=os.getgid())), \
             patch.object(os, "chown"):
            for day in ("01", "02", "03"):
                work = self.root / "work"
                work.mkdir()
                (work / "snapshot.json").write_text(day)
                self.api["seal"](work)
                rotate(ready, work, "202612" + day + "T230000Z")
        self.assertEqual(sorted(p.name for p in ready.iterdir()),
                         ["20261202T230000Z", "20261203T230000Z", "unrelated"])



    def test_collect_exact_scripts(self):
        from unittest.mock import patch
        fn = self.api["collect_tools"]
        for n in ("publish.sh","restore.sh","deploy"):
            (self.root/n).write_text("#!/bin/sh\necho ok\n")
            (self.root/n).chmod(0o700)
        with patch.dict(fn.__globals__, RESTORER=self.root/"restore.sh",
                        PUBLISHER=self.root/"publish.sh", RELEASE=self.root):
            (self.root/"bin").mkdir()
            (self.root/"deploy").rename(self.root/"bin/deploy")
            fn(self.root/"scripts")
            self.assertEqual({p.name for p in (self.root/"scripts").iterdir()},
                             {"restore.sh","lls-backup","deploy","publish.sh"})
            self.api["seal"](self.root)
            self.api["check"](self.root)
            (self.root/"scripts/publish.sh").write_bytes(b"changed")
            with self.assertRaises(ValueError):
                self.api["check"](self.root)

    def test_missing_or_symlink_script_stops_snapshot(self):
        fn=self.api["copy_script"]
        with self.assertRaises(FileNotFoundError):
            fn(self.root/"none",self.root/"copy")
        (self.root/"link").symlink_to(self.root/"key")
        with self.assertRaises(OSError):
            fn(self.root/"link",self.root/"copy")
        self.assertFalse((self.root/"copy").exists())

    def test_pg_start_failure_under_private_umask(self):
        import os
        import stat
        import subprocess
        from unittest.mock import patch
        fn = self.api["restore_test"]
        cluster = self.root/"postgresql"
        scope = fn.__globals__
        cid = "a"*64
        calls = []
        def run(args, **kw):
            calls.append(args[1])
            return subprocess.CompletedProcess(args, 1 if args[1] in ("exec", "rm") else 0,
                                               stdout="", stderr="Permission denied")
        prev = os.umask(0o077)
        try:
            with patch.object(scope["sp"], "check_output", return_value=cid) as start, \
                 patch.object(scope["sp"], "run", side_effect=run), \
                 patch.dict(scope, docker=lambda *a: "exited:1" if "ExitCode" in a[2] else "false"):
                with self.assertRaisesRegex(RuntimeError, r"exited:1.*Permission denied"):
                    fn(self.root, "postgres", cluster)
                self.assertNotIn("--rm", start.call_args.args[0])
        finally:
            os.umask(prev)
        self.assertEqual(calls, ["exec", "logs", "rm"])
        self.assertEqual(stat.S_IMODE(cluster.stat().st_mode), 0o711)
        self.assertEqual(stat.S_IMODE(self.root.stat().st_mode), 0o700)

    def test_unclean_shutdown_rejected_before_copy(self):
        from unittest.mock import patch
        fn=self.api["cold_copy"]
        import json
        mounts=json.dumps([dict(Type="bind",Source=str(self.root/"var/production/postgresql"),Destination="/var/lib/postgresql")])
        answers=iter([mounts,"","exited:137"])
        with patch.dict(fn.__globals__, RELEASE=self.root,docker=lambda *a:next(answers)):
            with self.assertRaisesRegex(RuntimeError,"did not stop cleanly"):
                fn("db","image",self.root/"new")
        self.assertFalse((self.root/"new").exists())

    def test_resume_database_before_php(self):
        from unittest.mock import patch
        import json
        restart=self.api["resume"]
        state=self.root/"state"
        ids={n:key*64 for n,key in zip(("database","php","nginx","notifications"),"abcd")}
        state.write_text(json.dumps(ids))
        started=[]
        def docker(*a):
            if a[0]=="start":
                started.append(a[-1])
            elif "Health" in a[2]:
                return "healthy"
            else:
                return "true" if a[-1] in started else "false"
        with patch.dict(restart.__globals__, STATE=state,docker=docker):
            restart()
        self.assertEqual(list(ids.values()),started)
        self.assertFalse(state.exists())

    def test_reuse_verified_image_file(self):
        from unittest.mock import patch
        import json
        fn=self.api["export_images"]
        cert=self.root/"cert"
        cert.write_bytes(b"test")
        first=self.root/"ready/preview/one"
        first.mkdir(parents=True)
        other=self.root/"second"
        other.mkdir()
        written=[]
        def enc(command,dest):
            written.append(command)
            dest.write_bytes(b"image")
        with patch.dict(fn.__globals__, ROOT=self.root,CERT=cert,encrypt_stream=enc):
            ref,checksum=fn({"db":"test"},first)
            (first/"snapshot.json").write_text(json.dumps(dict(image_set=ref,image_sha256=checksum)))
            fn({"db":"test"},other)
        self.assertTrue((first/"images.tar.zst.enc").samefile(other/"images.tar.zst.enc"))
        self.assertEqual(len(written),1)

if __name__ == "__main__":
    unittest.main()
