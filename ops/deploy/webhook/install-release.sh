#!/bin/sh
set -eu

test "$(id -u)" -eq 0
test "$(hostname -s)" = lls
test "$#" -eq 1
secret=$1
cd "$(dirname "$0")"
test -s "$secret"
grep -Eq '^[a-f0-9]{64}$' "$secret"
test "$(wc -l < "$secret")" -eq 1
systemctl is-active --quiet lls-webhook.service
if systemctl is-active --quiet lls-webhook-release.path; then
    echo 'Автопубликация уже включена. Настройка остановлена.' >&2
    exit 1
fi
test -z "$(find /var/lib/lls-webhook/inbox -mindepth 1 -maxdepth 1 -print -quit)"

umask 077
install -m 0755 release.py /usr/local/libexec/lls-webhook-release
install -m 0440 release.sudoers /etc/lls-webhook/release.sudoers
visudo -c -f /etc/lls-webhook/release.sudoers
install -m 0644 lls-webhook-release.service lls-webhook-release.path /etc/systemd/system/
systemd-analyze verify /etc/systemd/system/lls-webhook-release.service /etc/systemd/system/lls-webhook-release.path
runuser -u igor -- /usr/bin/python3 "$PWD/install-publish-hook.py" /home/igor/publish.sh
systemctl daemon-reload

# Check the actual sudo rules and publisher in the same private mount namespace.
systemd-run --wait --pipe --collect --unit=lls-webhook-publish-check \
    --property=BindReadOnlyPaths=/etc/lls-webhook/release.sudoers:/etc/sudoers \
    /bin/bash -ec '
        cd /var/www/LandLordService
        runuser -u igor -- sudo -n -v
        runuser -u igor -- sudo -n -l -- /usr/bin/env LLS_BUILD_X25519=1 ./bin/deploy
        runuser -u igor -- sudo -n -l -- /usr/bin/test ! -e /var/backups/lls/restart.json
        exec /usr/local/libexec/lls-webhook-release --check
    '

credentials=/etc/lls-webhook
previous=$(mktemp "$credentials/.previous.XXXXXXXX")
cp -p "$credentials/github.secret" "$previous"
install -m 0600 "$secret" "$credentials/github.secret"
if ! systemctl restart lls-webhook.service ||
   ! curl -fsS --retry 4 --retry-connrefused --retry-delay 1 --max-time 10 -o /dev/null http://172.17.0.1:18083/healthz; then
    mv -f -- "$previous" "$credentials/github.secret"
    systemctl restart lls-webhook.service
    exit 1
fi
rm -f -- "$previous"
systemctl enable --now lls-webhook-release.path
systemctl is-active lls-webhook-release.path
rm -f -- "$secret"
echo 'Приёмник и очередь автопубликации готовы. Выполнена только проверка publish.sh --check.'
