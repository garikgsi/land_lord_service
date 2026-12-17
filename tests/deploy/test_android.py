import importlib.machinery
import importlib.util
import json
import os
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch


loader = importlib.machinery.SourceFileLoader('android', str(Path(__file__).resolve().parents[2] / 'bin/android-release'))
android = importlib.util.module_from_spec(importlib.util.spec_from_loader('android', loader))
loader.exec_module(android)


class AndroidReleaseTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.directory = Path(temp.name)
        self.apk = self.directory / android.APK
        self.apk.write_bytes(b'local test artifact')
        self.manifest = self.directory / 'mobile/latest.json'
        self.manifest.parent.mkdir()
        self.previous = '{"versionCode": 1}'
        self.manifest.write_text(self.previous)
        self.data = dict(versionCode=2, versionName='1.1', sha256=android.checksum(self.apk),
                         sizeBytes=self.apk.stat().st_size, certificate='b' * 64, commit='a' * 40,
                         api='https://lls.example.test', releaseNotes='test')
        (self.directory / 'release.json').write_text(json.dumps(self.data))
        for mock in (patch.object(android, 'MANIFEST', self.manifest),
                     patch.object(android, 'output', return_value=self.data['commit']),
                     patch.dict(os.environ, APP_FRONTEND_URL=self.data['api'],
                                LLS_SIGNER_SHA256=self.data['certificate'], LLS_APK_SHA256=self.data['sha256'])):
            mock.start()
            self.addCleanup(mock.stop)

    def test_refuse_corrupt_artifact(self):
        self.apk.write_bytes(b'invalid')
        with self.assertRaises(SystemExit):
            android.validate(self.directory)

    def test_refuse_old_build(self):
        self.manifest.write_text('{"versionCode": 3}')
        with self.assertRaises(SystemExit):
            android.validate(self.directory)

    def test_download_must_match_before_replacing_manifest(self):
        def downloaded(command, **kwargs):
            if command[0] == 'curl':
                Path(command[-2]).write_bytes(body)
            return android.subprocess.CompletedProcess(command, 0)

        with patch.object(android.subprocess, 'run', side_effect=downloaded):
            body = b'not the release'
            with self.assertRaises(SystemExit):
                android.publish(self.directory, android.validate(self.directory))
            self.assertEqual(self.manifest.read_text(), self.previous)
            body = self.apk.read_bytes()
            android.publish(self.directory, android.validate(self.directory))
        manifest = json.loads(self.manifest.read_text())
        self.assertEqual(manifest['versionCode'], 2)
        self.assertTrue(manifest['apkUrl'].endswith('/android-2/land-lord-service.apk'))
        self.assertNotIn('commit', manifest)
        self.assertEqual(self.manifest.stat().st_mode & 0o777, 0o644)
