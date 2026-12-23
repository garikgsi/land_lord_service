import importlib.util
import json
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest.mock import Mock, patch


MODULE = Path(__file__).resolve().parents[2] / "ops/deploy/webhook/release.py"
SPEC = importlib.util.spec_from_file_location("webhook_release", MODULE)
release = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(release)


class WebhookReleaseTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        root = Path(temp.name)
        self.inbox = root / "inbox"
        self.inbox.mkdir()
        self.state = root / "status.json"
        self.revision = "a" * 40
        self.receipt = self.inbox / self.revision
        self.current = Mock(return_value=self.revision)
        self.publish = Mock(return_value=0)
        self.wait = Mock()
        self.notify = Mock()

    def process(self):
        return release.process(self.inbox, self.state, self.current, self.publish, self.wait, self.notify)

    def test_only_a_received_current_head_is_published(self):
        stale = self.inbox / ("b" * 40)
        stale.touch()
        self.assertEqual(self.process(), 0)
        self.assertFalse(stale.exists())
        self.publish.assert_not_called()
        self.receipt.touch()
        self.assertEqual(self.process(), 0)
        self.publish.assert_called_once_with(self.revision)
        self.assertFalse(self.receipt.exists())
        self.assertEqual(json.loads(self.state.read_text())["status"], "published")
        self.receipt.touch()
        self.assertEqual(self.process(), 0)
        self.publish.assert_called_once()

    def test_final_result_is_sent_once_after_retry(self):
        self.receipt.touch()
        self.publish.return_value = release.RETRY
        self.process()
        self.notify.assert_not_called()
        self.publish.return_value = 0
        with patch.object(release.time, "monotonic", side_effect=[100, 289.5]):
            self.assertEqual(self.process(), 0)
        self.receipt.touch()
        self.assertEqual(self.process(), 0)
        self.notify.assert_called_once_with(self.revision, "published", 189)

    def test_delivery_timeout_does_not_change_success_or_requeue(self):
        self.receipt.touch()
        self.notify.side_effect = subprocess.TimeoutExpired("notify", 20)
        self.assertEqual(self.process(), 0)
        self.assertFalse(self.receipt.exists())
        self.assertEqual(json.loads(self.state.read_text())["status"], "published")

    def test_failure_notifies_and_preserves_exit_code(self):
        self.receipt.touch()
        self.publish.return_value = 7
        self.assertEqual(self.process(), 7)
        self.notify.assert_called_once_with(self.revision, "failed", 0)
        self.assertEqual(json.loads(self.state.read_text())["status"], "failed")

    def test_result_text_and_unprivileged_delivery(self):
        config = self.state.parent / "user"
        config.write_text("123\n")
        with patch.object(release, "PUSH_USER", config), patch.object(release, "run_as_owner") as run:
            release.notify_result(self.revision, "published", 189)
            run.assert_called_once()
            self.assertEqual(run.call_args.args[-4:], (
                "send", "123", self.revision, "push в main · aaaaaaa · успешно · 3 мин 09 с",
            ))
            self.assertIn("--no-deps", run.call_args.args)
            self.assertIn(str(release.PUSH_DIR / "compose.push.yaml"), run.call_args.args)
            self.assertEqual(run.call_args.kwargs, {"timeout": 40, "check": True})
            release.notify_result(self.revision, "failed", 5)
            self.assertIn("ошибка · 0 мин 05 с", run.call_args.args[-1])

    def test_disabled_or_invalid_recipient_skips_docker(self):
        config = self.state.parent / "user"
        with patch.object(release, "PUSH_USER", config), patch.object(release, "run_as_owner") as run:
            release.notify_result(self.revision, "published", 1)
            config.write_text("1 2")
            with self.assertRaises(ValueError):
                release.notify_result(self.revision, "published", 1)
            run.assert_not_called()

    def test_failed_publisher_start_is_final(self):
        self.receipt.touch()
        self.publish.side_effect = OSError()
        self.assertEqual(self.process(), 1)
        self.notify.assert_called_once_with(self.revision, "failed", 0)
        self.assertFalse(self.receipt.exists())

    def test_a_new_push_during_the_release_stays_queued(self):
        later = self.inbox / ("b" * 40)

        def publish_revision(_revision):
            later.touch()
            return 0

        self.publish.side_effect = publish_revision
        self.receipt.touch()
        self.assertEqual(self.process(), 0)
        self.assertTrue(later.is_file())
        self.assertFalse(self.receipt.exists())

    def test_a_git_failure_and_a_busy_release_leave_the_receipt(self):
        self.receipt.touch()
        self.current.side_effect = subprocess.CalledProcessError(1, "git")
        self.assertEqual(self.process(), 0)
        self.assertTrue(self.receipt.exists())
        self.publish.assert_not_called()
        self.current.side_effect = None
        self.publish.return_value = release.RETRY
        self.assertEqual(self.process(), 0)
        self.assertTrue(self.receipt.exists())
        self.assertEqual(json.loads(self.state.read_text())["status"], "deferred")
        self.publish.return_value = 0
        self.assertEqual(self.process(), 0)
        self.assertFalse(self.receipt.exists())

    def test_a_failed_or_interrupted_attempt_is_not_repeated(self):
        for status in ("running", "failed"):
            with self.subTest(status=status):
                release.record(self.state, self.revision, status)
                self.receipt.touch()
                self.assertEqual(self.process(), 0)
                self.assertFalse(self.receipt.exists())
        self.publish.assert_not_called()


if __name__ == "__main__":
    unittest.main()
