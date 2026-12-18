"""Exercise packaging and cleanup without connecting to a server or running migrations."""
import os
from pathlib import Path
import shutil
import subprocess as sp
import tempfile
import unittest

PROJECT = Path(__file__).resolve().parents[2]


class RemotePublishTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name).resolve()
        tools = self.root / "tools"
        tools.mkdir()
        (self.root / "bin").mkdir()
        (self.root / "ops/deploy").mkdir(parents=True)
        for f in ("remote-publish.sh", "ops/deploy/receive.sh", "bin/deploy"):
            shutil.copyfile(PROJECT/f, self.root/f)
        (self.root/"bin/check-production").write_text("print('checked')\n")
        self.env = dict(os.environ, PATH=f"{tools}:/usr/bin:/bin:/usr/sbin:/sbin",
                        FIXTURE=str(self.root), DOCKER_HOST="")
        for exe in ("git", "docker", "ssh", "rsync"):
            f = tools/exe
            f.write_text(r"""#!/usr/bin/env python3
import io, json, os, sys, tarfile
from pathlib import Path
root = Path(os.environ["FIXTURE"])
tool = Path(sys.argv[0]).name
args = sys.argv[1:]
line = " ".join(args)
with (root/"events").open("a") as out:
    print(tool,line,file=out)
rev = "a"*40
if tool == "git":
    if "--show-toplevel" in args: print(root)
    elif "get-url" in args: print("https://github.com/garikgsi/land_lord_service.git")
    elif "rev-parse" in args: print(rev)
    elif "ls-remote" in args: print(("b"*40 if os.getenv("RACE") else rev)+"\trefs/heads/main")
    elif "show" in args: print("#!/bin/sh\n# --prebuilt")
    elif "archive" in args: print("source")
elif tool == "ssh":
    if "bash -se" in line: print(rev)
    if "sudo /bin/bash" in line:
        assert not list((root/"var").glob("remote-publish.*/*.tar"))
elif tool == "rsync":
    import hashlib
    directory=Path(args[-2])
    for entry in (directory/"SHA256SUMS").read_text().splitlines():
        sha,name=entry.split()
        assert hashlib.sha256((directory/name).read_bytes()).hexdigest()==sha
elif tool == "docker":
    if args[:2]==["context","show"]: print("desktop-linux")
    if args[0]=="info": print("linux")
    if args[:2]==["image","ls"] and os.getenv("EXISTING"): print("helper")
    if args[0]=="ps" and os.getenv("BUSY"): print("another-builder")
    if args[0]=="inspect" or args[:2]==["image","inspect"]: print("helper")
    if args[:2]==["buildx","build"]:
        sys.stdin.read()
        if os.getenv("FAIL"): sys.exit(22)
        tag=args[args.index("--tag")+1]
        assert args[args.index("--platform")+1]=="linux/amd64"
        dst=args[args.index("--output")+1].split("dest=")[1]
        with tarfile.open(dst,"w") as archive:
            for name,obj in [
                ("manifest.json",[dict(Config="config.json",RepoTags=[tag],Layers=["layer"])]),
                ("config.json",dict(os="linux",architecture=os.getenv("ARCH","amd64"),
                  config=dict(Labels={"org.opencontainers.image.revision":rev}))),
                ("layer",{})]:
                b=json.dumps(obj).encode()
                m=tarfile.TarInfo(name)
                m.size=len(b)
                archive.addfile(m,io.BytesIO(b))
""")
            f.chmod(0o700)

    def invoke(self, *args, **env):
        result = sp.run(["/bin/bash", str(self.root/"remote-publish.sh"), *args],
                        cwd=self.root, env=dict(self.env, **env), text=True, capture_output=True)
        self.assertFalse(list((self.root/"var").glob("remote-publish.*")))
        return result, (self.root/"events").read_text()

    def test_build_only(self):
        result, calls = self.invoke("--build-only")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertNotIn("ssh ", calls)
        self.assertNotIn("rsync ", calls)
        self.assertIn("buildx rm --force lls-mac-", calls)
        self.assertIn("docker image rm --no-prune moby/buildkit", calls)

    def test_keeps_existing_buildkit(self):
        result, calls = self.invoke("--build-only", EXISTING="1")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertNotIn("image rm", calls)
        self.assertNotIn("prune ", calls)

    def test_keeps_shared_buildkit(self):
        result, calls = self.invoke("--build-only", BUSY="1")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertNotIn("image rm", calls)

    def test_failure_removes_builder_and_prevents_delivery(self):
        result, calls = self.invoke(FAIL="yes")
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("docker buildx rm", calls)
        self.assertNotIn("rsync ", calls)
        self.assertNotIn("sudo ", calls)

    def test_wrong_architecture_blocked(self):
        result, calls = self.invoke(ARCH="arm64")
        self.assertNotEqual(result.returncode, 0)
        self.assertNotIn("rsync ", calls)

    def test_main_changed_during_transfer(self):
        result, calls = self.invoke(RACE="yes")
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("rsync ", calls)
        self.assertNotIn("sudo ", calls)

    def test_check_does_not_build_or_deliver(self):
        result, calls = self.invoke("--check")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertNotIn("buildx build", calls)
        self.assertNotIn("rsync ", calls)
        self.assertNotIn("sudo ", calls)

    def test_same_revision_rebuild(self):
        result, calls = self.invoke()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("flock -n /home/igor/.lls-publish.lock", calls)
        self.assertEqual(calls.count("sudo /bin/bash"), 1)
        self.assertNotIn("git bundle create", calls)


if __name__ == "__main__":
    unittest.main()

