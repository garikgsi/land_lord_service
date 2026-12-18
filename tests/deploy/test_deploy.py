import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import unittest


class DeployTest(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.addCleanup(self.directory.cleanup)
        self.root = Path(self.directory.name)
        (self.root / "bin").mkdir()
        shutil.copyfile(Path(__file__).resolve().parents[2] / "bin/deploy", self.root / "bin/deploy")
        (self.root / ".env.production").write_text("test-only-config\n")
        docker = self.root / "bin/docker"
        docker.write_text(
            "#!" + sys.executable + "\n"
            "import json, os, sys\n"
            "from pathlib import Path\n"
            "args=sys.argv[1:]\n"
            "with open(os.environ['DEPLOY_TEST_LOG'],'a') as f: f.write(json.dumps(args)+'\\n')\n"
            "command=' '.join(args)\n"
            "stage=os.environ.get('DEPLOY_TEST_FAIL','')\n"
            "if stage=='missing-image' and args[-1:] == ['images']: sys.exit(14)\n"
            "if 'ps --all --quiet' in command: print('old-container')\n"
            "if args[:2] == ['container', 'inspect']: print('/old-container sha256:removed-image example:production')\n"
            "if 'ps -q database' in command: print('db-id')\n"
            "if 'State.Health.Status' in command: print('healthy')\n"
            "if 'image inspect' in command: print('linux/amd64 ' + 'a'*40)\n"
            "if stage=='build' and 'build php nginx' in command: sys.exit(11)\n"
            "if stage=='backup' and 'pg_dump' in command: sys.exit(12)\n"
            "if stage=='migration' and 'doctrine:migrations:migrate' in command: sys.exit(13)\n"
            "if 'pg_dump' in command: print('fake-dump')\n"
            "if 'tar -C' in command: print('fake-avatar-archive')\n"
        )
        docker.chmod(0o755)
        self.env = dict(os.environ, PATH=str(self.root / "bin") + os.pathsep + os.environ["PATH"],
                        DEPLOY_TEST_LOG=str(self.root / "commands.jsonl"))

    def deploy(self, *args, fail=""):
        return subprocess.run(["sh", str(self.root / "bin/deploy"), *args],
                              cwd=self.root, env=dict(self.env, DEPLOY_TEST_FAIL=fail),
                              capture_output=True, text=True)

    def commands(self):
        return [json.loads(line) for line in (self.root / "commands.jsonl").read_text().splitlines()]

    def test_android_only_uses_health_check_and_never_starts_web_deployment(self):
        for name in ['gh', 'curl', 'android-release']:
            executable = self.root / 'bin' / name
            executable.write_text('#!/bin/sh\necho "$@" >> android.log\n')
            executable.chmod(0o755)
        docker = self.root / 'bin/docker'
        with docker.open('a') as stream:
            stream.write("if 'config --format json' in command: print(json.dumps({'services':{'php':{'environment':{'APP_FRONTEND_URL':'https://example.test'}}}}))\n")
        result = self.deploy('--android-only', 'signed')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual((self.root / 'android.log').read_text().splitlines(), [f'check {self.root.resolve()}/signed', f'publish {self.root.resolve()}/signed'])
        commands = [' '.join(command) for command in self.commands()]
        self.assertTrue(any('/api/healthz' in command for command in commands))
        self.assertFalse(any('migrate' in command or 'stop ' in command or 'build ' in command for command in commands))
        self.assertFalse((self.root / 'var/production/deploy.lock').exists())

    def test_check_from_another_directory_via_symlink_uses_release_paths(self):
        with tempfile.TemporaryDirectory() as other:
            shortcut = Path(other) / 'deploy'
            shortcut.symlink_to(self.root / 'bin/deploy')
            env_file = self.root / 'config with spaces.env'
            env_file.write_text('test-only-config\n')
            result = subprocess.run(['sh', str(shortcut), '--check', '--env-file', env_file.name],
                                    cwd=other, env=self.env, capture_output=True, text=True)
            self.assertEqual(result.returncode, 0, result.stderr)
            root = self.root.resolve()
            self.assertEqual(self.commands()[-1], [
                'compose', '--project-directory', str(root),
                '--env-file', str(root / env_file.name), '-f', str(root / 'compose.production.yaml'),
                'config', '--quiet',
            ])
            self.assertFalse((Path(other) / 'var').exists())

    def test_absolute_environment_path_is_preserved(self):
        with tempfile.TemporaryDirectory() as other:
            env_path = Path(other) / 'release.env'
            env_path.write_text('test-only-config\n')
            result = self.deploy('--check', '--env-file', str(env_path))
            self.assertEqual(result.returncode, 0, result.stderr)
            self.assertIn(str(env_path), self.commands()[-1])

    def test_check_does_not_mutate_services_or_create_data(self):
        result = self.deploy("--check")
        self.assertEqual((result.returncode, len(self.commands()), (self.root / "var").exists()),
                         (0, 3, False))

    def test_success_backs_up_before_migration_and_checks_health(self):
        result = self.deploy()
        commands = [" ".join(command) for command in self.commands()]
        backup = next(i for i, command in enumerate(commands) if "pg_dump" in command)
        migration = next(i for i, command in enumerate(commands) if "doctrine:migrations:migrate" in command)
        backup_dir = next((self.root / "var/production/backups").iterdir())
        self.assertEqual(
            (result.returncode, backup < migration,
             (backup_dir / "database.dump").read_text(),
             (backup_dir / "avatars.tar.gz").read_text(),
             (backup_dir / "contract-files.tar.gz").read_text(),
             any("--wait --wait-timeout 120 nginx" in command for command in commands),
             (self.root / "var/production/deploy.lock").exists()),
            (0, True, "fake-dump\n", "fake-avatar-archive\n", "fake-avatar-archive\n", True, False)
        )

    def test_notification_worker_stops_before_backup_and_starts_after_migrations(self):
        result = self.deploy()
        commands = [" ".join(command) for command in self.commands()]
        stop = next(i for i, c in enumerate(commands) if "stop nginx php notifications" in c)
        backup = next(i for i, c in enumerate(commands) if "pg_dump" in c)
        migration = next(i for i, c in enumerate(commands) if "doctrine:migrations:migrate" in c)
        start = next(i for i, c in enumerate(commands) if "--force-recreate notifications" in c)
        self.assertEqual((result.returncode, stop < backup < migration < start), (0, True))

    def test_missing_old_image_does_not_abort_container_inventory(self):
        result = self.deploy(fail="missing-image")
        backup_dir = next((self.root / "var/production/backups").iterdir())
        images = (backup_dir / "images.txt").read_text()
        self.assertEqual(
            (result.returncode, "sha256:removed-image" in images,
             (backup_dir / "database.dump").exists(),
             any("doctrine:migrations:migrate" in " ".join(c) for c in self.commands())),
            (0, True, True, True)
        )

    def test_prebuilt_reuses_backup_and_migration_without_build_or_pull(self):
        rev = "a" * 40
        result = self.deploy("--prebuilt", rev)
        self.assertEqual(result.returncode, 0, result.stderr)
        calls = [" ".join(c) for c in self.commands()]
        self.assertFalse(any(" build " in c or " pull " in c for c in calls))
        self.assertTrue(all("--no-build" in c and "--pull never" in c
                            for c in calls if " up " in c))
        self.assertFalse(any(" up " in c and c.endswith(" database") for c in calls))
        self.assertTrue(any("config --quiet" in c for c in calls))
        self.assertEqual(sum("image inspect" in c for c in calls), 2)
        positions = [next(i for i, c in enumerate(calls) if part in c)
                     for part in ("stop nginx php notifications", "pg_dump", "doctrine:migrations:migrate",
                                  "--force-recreate php", "--force-recreate notifications")]
        self.assertEqual(positions, sorted(positions))
        self.assertTrue(all("offline.yaml" in c for c in calls if " run " in c))

    def test_delivered_runner_uses_production_directories(self):
        with tempfile.TemporaryDirectory() as inbox:
            runner = Path(inbox) / "runner"
            shutil.copyfile(self.root / "bin/deploy", runner)
            result = subprocess.run(["/bin/sh", str(runner), "--prebuilt", "a" * 40],
                                    cwd=self.root, env=self.env, text=True, capture_output=True)
            self.assertEqual(result.returncode, 0, result.stderr)
            self.assertFalse((Path(inbox) / "var").exists())
            self.assertEqual(len(list(self.root.glob("var/production/backups/*/database.dump"))), 1)
            for cmd in self.commands():
                if "--project-directory" in cmd:
                    self.assertEqual(cmd[cmd.index("--project-directory")+1], str(self.root.resolve()))

    def test_wrong_image_stops_before_changing_production(self):
        result = self.deploy("--prebuilt", "b" * 40)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("Wrong image", result.stderr)
        self.assertEqual([cmd[:2] for cmd in self.commands()], [["image", "inspect"]])

    def test_prebuilt_check_stays_read_only(self):
        result = self.deploy("--prebuilt", "a" * 40, "--check")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertFalse(any("tag" in c or "stop" in c or "run" in c or "up" in c
                             for c in self.commands()))

    def test_prebuilt_bad_revision(self):
        self.assertNotEqual(self.deploy("--prebuilt", "../bad").returncode, 0)
        self.assertFalse((self.root / "commands.jsonl").exists())

    def test_failed_build_never_stops_web_or_runs_migration(self):
        result = self.deploy(fail="build")
        self.assertEqual((result.returncode, any("stop" in c or "run" in c for c in self.commands()),
                          (self.root / "var/production/deploy.lock").exists()), (11, False, False))

    def test_failed_backup_stops_deployment_before_migration(self):
        result = self.deploy(fail="backup")
        commands = [" ".join(command) for command in self.commands()]
        self.assertEqual((result.returncode,
                          any("doctrine:migrations:migrate" in c for c in commands),
                          sum("stop nginx php" in c for c in commands),
                          len(list(self.root.glob("var/production/backups/*/database.dump.partial")))),
                         (12, False, 2, 1))

    def test_failed_migration_never_starts_web_and_keeps_backup(self):
        result = self.deploy(fail="migration")
        commands = [" ".join(command) for command in self.commands()]
        self.assertEqual((result.returncode,
                          any("--force-recreate" in c for c in commands),
                          len(list(self.root.glob("var/production/backups/*/database.dump")))),
                         (13, False, 1))

    def test_existing_lock_prevents_build(self):
        (self.root / "var/production/deploy.lock").mkdir(parents=True)
        result = self.deploy()
        self.assertEqual((result.returncode,
                          any("build" in c for c in self.commands()),
                          (self.root / "var/production/deploy.lock").is_dir()), (1, False, True))

    def test_missing_env_fails_before_docker(self):
        (self.root / ".env.production").unlink()
        result = self.deploy()
        self.assertEqual((result.returncode, (self.root / "commands.jsonl").exists()), (1, False))


if __name__ == "__main__":
    unittest.main()
