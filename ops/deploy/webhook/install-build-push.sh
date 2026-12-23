#!/bin/sh
# Run as root with a private staging directory containing the four source files.
# Read the recipient email from stdin. No release, migration or real FCM send.
set -eu
umask 077
test "$(id -u)" -eq 0
test "$(hostname -s)" = lls
test "$#" -eq 1
src=$(realpath "$1")
lib=/usr/local/libexec
handler=$lib/lls-webhook-release
helper=$lib/lls-build-push
config=/etc/lls-webhook/build-push-user
project=/var/www/LandLordService

check_idle() {
    systemctl is-active --quiet lls-webhook-release.path
    case "$(systemctl show -p ActiveState --value lls-webhook-release.service)" in
        inactive|failed) ;;
        *) echo 'Release in progress.' >&2; exit 1 ;;
    esac
    test ! -e "$project/var/production/deploy.lock"
}

check_idle
test -x "$handler"
test ! -e "$config"
test ! -e "$helper"
work=$(mktemp -d "$lib/.build-push.XXXXXXXX")
trap 'rm -f -- "$work/compose.push.yaml" "$work/notify.php" "$work/FirebaseMessaging.php" "$work/PushDeviceService.php" "$work/release.py"; rmdir "$work" 2>/dev/null || true' EXIT
install -m 0644 "$src/notify.php" "$src/FirebaseMessaging.php" "$src/PushDeviceService.php" "$work/"
install -m 0755 "$src/release.py" "$work/release.py"
# Compose 2.26 has no --pull flag for run.
printf 'services:\n  notifications:\n    pull_policy: never\n' > "$work/compose.push.yaml"
chmod 0644 "$work/compose.push.yaml"
chmod 0755 "$work"

# Validate with exactly the same sudo policy, image and mounts as the release unit.
cd "$project"
result=$(systemd-run --quiet --wait --pipe --collect --working-directory="$project" \
    --property=BindReadOnlyPaths=/etc/lls-webhook/release.sudoers:/etc/sudoers \
    /usr/bin/python3 "$work/release.py" --check-push) || {
    echo "Push check failed. $result" >&2
    exit 1
}
printf '%s\n' "$result" | awk 'NR != 1 || !/^[1-9][0-9]* [0-9]+ [0-9]+$/ {exit 1}'
read -r recipient devices validated <<EOF
$result
EOF
echo "Android devices: $devices. FCM validated: $validated."
test "$devices" = "$validated"
check_idle
backup=$(mktemp -d /etc/lls-webhook/before-push.XXXXXXXX)
cp -p "$handler" "$backup/release.py"
echo "Previous handler saved in $backup"
printf '%s\n' "$recipient" > "$backup/user"
mv -T "$backup/user" "$config"
mv -T "$work" "$helper"
mv -T "$helper/release.py" "$handler"
echo 'Build push enabled. No release or message sent.'
