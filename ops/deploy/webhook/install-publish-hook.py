#!/usr/bin/python3
"""Add revision pinning to the installed CRM publish.sh."""

import os
from pathlib import Path
import shutil
import stat
import subprocess
import sys
import tempfile


def update(text):
    marker = "# Pin automated publication to the verified GitHub event."
    if marker in text:
        return text

    def replace_once(before, after):
        nonlocal text
        if text.count(before) != 1:
            raise ValueError(f"Unexpected publish.sh layout at {before.splitlines()[0]}")
        text = text.replace(before, after, 1)

    replace_once(
        'case "$#" in\n',
        '''# Pin automated publication to the verified GitHub event.
expected_release=${LLS_EXPECTED_RELEASE:-}
defer_release() {
    if [[ -n $expected_release ]]; then
        echo "Публикация отложена. $*" >&2
        exit 75
    fi
    fail "$@"
}
case "$#" in
''',
    )
    replace_once(
        'flock -n 9 || fail',
        'flock -n 9 || defer_release',
    )
    replace_once(
        'test ! -e var/production/deploy.lock || fail',
        'test ! -e var/production/deploy.lock || defer_release',
    )
    replace_once(
        "[[ ! -e var/production/deploy.lock ]] || fail",
        "[[ ! -e var/production/deploy.lock ]] || defer_release",
    )
    replace_once(
        "if systemctl is-active --quiet lls-backup.service; then fail",
        "if systemctl is-active --quiet lls-backup.service; then defer_release",
    )
    replace_once(
        'echo "origin/main $remote"\n',
        '''if [[ -n $expected_release && $remote != "$expected_release" ]]; then
    defer_release 'origin/main обновилась до запуска.'
fi
echo "origin/main $remote"
''',
    )
    replace_once(
        'git merge-base --is-ancestor "$old" "$target" || fail \'Fast-forward невозможен.\'\n',
        '''git merge-base --is-ancestor "$old" "$target" || fail 'Fast-forward невозможен.'
if [[ -n $expected_release ]]; then
    git grep -Fq 'proxy_pass http://lls-webhook:18083;' "$target" -- docker/nginx/production.conf &&
    git grep -Fq 'lls-webhook:host-gateway' "$target" -- compose.production.yaml ||
        fail 'В main отсутствует конфигурация маршрута webhook. Добавьте её в релиз.'
fi
''',
    )
    return text


def install(publisher):
    if publisher.is_symlink() or not publisher.is_file():
        raise ValueError("Expected the installed regular publish.sh")
    before = publisher.read_text()
    after = update(before)
    if after == before:
        return
    with tempfile.NamedTemporaryFile(mode="w", dir=publisher.parent, delete=False) as pending:
        pending.write(after)
        candidate = Path(pending.name)
    try:
        subprocess.run(["/bin/bash", "-n", candidate], check=True)
        mode = stat.S_IMODE(publisher.stat().st_mode)
        candidate.chmod(mode)
        with tempfile.NamedTemporaryFile(prefix="publish.before-webhook.", dir=publisher.parent, delete=False) as backup:
            shutil.copyfile(publisher, backup.name)
            print(f"Saved publish.sh backup: {backup.name}")
        os.replace(candidate, publisher)
    finally:
        candidate.unlink(missing_ok=True)


if __name__ == "__main__":
    install(Path(sys.argv[1]))
