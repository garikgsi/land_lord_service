#!/usr/bin/python3
"""Deploy a signed push after confirming that its SHA is still the head of main."""

import json
import os
from pathlib import Path
import re
import subprocess
import sys
import time

PROJECT = Path("/var/www/LandLordService")
INBOX = Path("/var/lib/lls-webhook/inbox")
STATE = Path("/var/lib/lls-webhook-release/status.json")
PUBLISH = "/home/igor/publish.sh"
PUSH_USER = Path("/etc/lls-webhook/build-push-user")
PUSH_DIR = Path("/usr/local/libexec/lls-build-push")
ORIGIN = "https://github.com/garikgsi/land_lord_service.git"
BRANCH = "refs/heads/main"
SHA = re.compile(r"[0-9a-f]{40}")
RETRY = 75


def run_as_owner(*args, **options):
    return subprocess.run(
        ["/usr/sbin/runuser", "-u", "igor", "--", *args],
        cwd=PROJECT,
        **options,
    )


def origin_revision():
    result = run_as_owner(
        "/usr/bin/git", "ls-remote", "--exit-code", ORIGIN, BRANCH,
        env={**os.environ, "GIT_TERMINAL_PROMPT": "0",
             "GIT_SSL_CIPHER_LIST": "NORMAL:-GROUP-ALL:+GROUP-X25519"},
        capture_output=True,
        text=True,
        check=True,
        timeout=30,
    )
    revision, _, ref = result.stdout.rstrip("\n").partition("\t")
    if ref != BRANCH or SHA.fullmatch(revision) is None:
        raise ValueError("Unexpected origin/main response")
    return revision


def record(state, revision, status):
    pending = state.with_suffix(".tmp")
    pending.write_text(json.dumps({"revision": revision, "status": status}) + "\n")
    os.replace(pending, state)


def notify_result(revision, status, seconds):
    minutes, seconds = divmod(seconds, 60)
    result = "успешно" if status == "published" else "ошибка"
    text = f"push в main · {revision[:7]} · {result} · {minutes} мин {seconds:02d} с"
    print(f"Сборка LLS · {text}", flush=True)
    if not PUSH_USER.is_file():
        return
    recipient = PUSH_USER.read_text(encoding="ascii").strip()
    if not re.fullmatch(r"[1-9][0-9]{0,9}", recipient):
        raise ValueError("Invalid build push recipient")
    run_push(PUSH_DIR, "send", recipient, revision, text)


def run_push(directory, *args):
    # A failed deployment may leave the normal worker stopped. Use the local
    # notifications image with its read-only FCM mount, without starting services.
    run_as_owner(
        "/usr/bin/sudo", "-n", "/usr/bin/docker", "compose", "--env-file", ".env.production",
        "-f", "compose.production.yaml", "-f", str(directory / "compose.push.yaml"),
        "run", "--rm", "--no-deps",
        "-T", "-v", f"{directory}:/run/build-push:ro", "notifications",
        "php", "/run/build-push/notify.php", *args,
        timeout=40, check=True,
    )


def process(inbox, state, current_revision, publish, wait, notify=notify_result):
    batch = list(inbox.iterdir())
    if not batch:
        return 0

    invalid = [receipt for receipt in batch if not SHA.fullmatch(receipt.name) or not receipt.is_file()]
    for receipt in invalid:
        # Quarantine unexpected entries so the path unit does not start this job repeatedly.
        rejected = state.parent / "invalid"
        rejected.mkdir(exist_ok=True)
        pending = rejected / str(time.time_ns())
        receipt.rename(pending)
        print(f"Ignored unexpected inbox entry, saved in {pending}", flush=True)
    batch = [receipt for receipt in batch if receipt not in invalid]
    if not batch:
        return 0

    try:
        revision = current_revision()
    except (subprocess.SubprocessError, ValueError) as error:
        print(f"Cannot verify origin/main, leaving push queued: {error}", flush=True)
        wait()
        return 0

    candidate = inbox / revision
    for receipt in batch:
        if receipt != candidate:
            receipt.unlink(missing_ok=True)
            print(f"Skipped {receipt.name}: origin/main is {revision}", flush=True)
    if candidate not in batch:
        return 0

    previous = json.loads(state.read_text()) if state.exists() else {}
    if previous.get("revision") == revision and previous.get("status") != "deferred":
        candidate.unlink(missing_ok=True)
        print(f"Skipped {revision}: previous attempt is {previous['status']}", flush=True)
        return 0

    record(state, revision, "running")
    print(f"Publishing origin/main {revision}", flush=True)
    started = time.monotonic()
    try:
        result = publish(revision)
    except (OSError, subprocess.SubprocessError) as error:
        print(f"Publisher failed: {type(error).__name__}", flush=True)
        result = 1
    if result == RETRY:
        record(state, revision, "deferred")
        wait()
        return 0
    status = "failed" if result else "published"
    record(state, revision, status)
    candidate.unlink(missing_ok=True)
    print(f"{revision}: {status}", flush=True)
    # Delivery is best effort. A failure here must never replay a deployment.
    try:
        notify(revision, status, int(time.monotonic() - started))
    except (OSError, ValueError, subprocess.SubprocessError) as error:
        print(f"Build notification failed: {type(error).__name__}", flush=True)
    return result


def publish(revision):
    env = {**os.environ, "LLS_EXPECTED_RELEASE": revision}
    result = run_as_owner(PUBLISH, env=env)
    if result.returncode == 0:
        head = run_as_owner("/usr/bin/git", "rev-parse", "HEAD", capture_output=True, text=True)
        if head.returncode or head.stdout.strip() != revision:
            print("Published revision does not match the queued SHA", flush=True)
            return 1
    return result.returncode


def main():
    if sys.argv[1:] == ["--check-push"]:
        run_push(PUSH_DIR if PUSH_DIR.is_dir() else Path(__file__).resolve().parent, "check")
        return 0
    if sys.argv[1:] == ["--check"]:
        return run_as_owner(PUBLISH, "--check").returncode
    if sys.argv[1:]:
        raise SystemExit("Expected --check, --check-push or no arguments")
    return process(INBOX, STATE, origin_revision, publish, lambda: time.sleep(30))


if __name__ == "__main__":
    sys.exit(main())
