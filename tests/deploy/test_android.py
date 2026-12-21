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


class AndroidAutoReleaseTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.firebase = self.root / 'google-services.json'
        self.firebase.write_text('{}')
        self.manifest = self.root / 'latest.json'
        self.manifest.write_text(json.dumps(dict(versionCode=1, versionName='1.0')))
        self.revision = 'a' * 40
        for mock in (
            patch.object(android, 'ROOT', self.root),
            patch.object(android, 'MANIFEST', self.manifest),
            patch.dict(os.environ, LLS_ANDROID_FIREBASE=str(self.firebase),
                       VITE_API_BASE_URL='https://lls.example.test', GH_TOKEN='fixture'),
        ):
            mock.start()
            self.addCleanup(mock.stop)

    def test_fingerprint_tracks_client_paths_and_firebase(self):
        with patch.object(android, 'node_image', return_value='node:26'), patch.object(
            android.subprocess, 'check_output', return_value=b'frontend tree'
        ) as checkout:
            before = android.source_fingerprint(self.revision, self.firebase, 'https://lls.example.test')
            self.firebase.write_text('{"changed": true}')
            after = android.source_fingerprint(self.revision, self.firebase, 'https://lls.example.test')
        self.assertNotEqual(before, after)
        paths = checkout.call_args.args[0]
        self.assertIn('frontend/src', paths)
        self.assertIn('frontend/android', paths)
        self.assertNotIn('backend', paths)

    def test_unchanged_legacy_release_skips_build_and_publish(self):
        with patch.object(android, 'output', return_value=self.revision), patch.object(
            android, 'release_tags', return_value={1: 'b' * 40}
        ), patch.object(android, 'source_fingerprint', return_value='unchanged'), patch.object(
            android, 'build'
        ) as build, patch.object(android, 'publish') as publish:
            android.auto_release()
        build.assert_not_called()
        publish.assert_not_called()

    def test_reuses_prepared_artifact_after_publication_failure(self):
        fingerprint = 'c' * 64
        directory = self.root / 'var/android-auto'
        old_revision = 'b' * 40
        prepared = directory / f'release-2-{old_revision}-{fingerprint}'
        prepared.mkdir(parents=True)
        apk = prepared / android.APK
        apk.write_bytes(b'artifact')
        data = dict(versionCode=2, sha256=android.checksum(apk), sourceFingerprint=fingerprint, commit=old_revision)
        (prepared / 'release.json').write_text(json.dumps(data))
        self.manifest.write_text(json.dumps(dict(versionCode=1, versionName='1.0', sourceFingerprint='d' * 64)))
        with patch.object(android, 'output', return_value=self.revision), patch.object(
            android, 'source_fingerprint', return_value=fingerprint
        ), patch.object(android, 'build') as build, patch.object(
            android, 'validate', return_value=data
        ), patch.object(android, 'publish', side_effect=[RuntimeError('temporarily unavailable'), None]) as publish:
            with self.assertRaises(RuntimeError):
                android.auto_release()
            self.assertEqual(android.read_manifest()['versionCode'], 1)
            android.auto_release()
        build.assert_not_called()
        self.assertEqual(publish.call_count, 2)
        publish.assert_called_with(prepared, data)
