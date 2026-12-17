#!/bin/bash
set -eu
umask 077
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
cd "$work"
export TEST_ROOT=$work
mkdir share remote remote/{preview,production}
cat > fake-ssh <<'END'
#!/bin/sh
set -eu
while [ "$#" -gt 0 ] && [ "$1" != "192.168.88.243" ]; do shift; done
shift
export SSH_ORIGINAL_COMMAND="$*"
exec /usr/bin/rrsync -ro "$TEST_ROOT/remote"
END
chmod +x fake-ssh
sed -e '/^set -- \/volume/d' -e '/^test .*ambiguous/d' -e "s|^BASE=.*|BASE=$work/share|" -e "s|^shell=.*|shell=$work/fake-ssh|" -e "s|^test .* = llsbackup$|true|" "$1" > pull
grep -Fq -- '-oHostKeyAlgorithms=ssh-ed25519 ' "$1"
grep -Fq -- '-oStrictHostKeyChecking=yes ' "$1"
sh -n pull
sh pull >/dev/null
test -s share/LLS-NAS.pub
snapshot() {
 path="remote/$1/$2"
 mkdir -p "$path"/{contract-files,avatars,mobile}
 head -c 16384 /dev/zero > "$path/contract-files/test file"
 touch -t 202611101102 "$path/contract-files/test file"
 mkdir "$path/scripts"
 for name in lls-backup restore.sh publish.sh deploy; do echo script > "$path/scripts/$name"; done
 cp "$path/scripts/restore.sh" "$path/restore.sh"
 echo cold > "$path/LLS.tar.zst.enc"
 echo images > "$path/images.tar.zst.enc"
 touch -t 202611101102 "$path/images.tar.zst.enc"
 echo data > "$path/database.dump"
 echo config > "$path/settings.cms"
 echo "$2" > "$path/snapshot.json"
 (cd "$path" && find . -type f -print0 | sort -z | xargs -0 sha256sum) > "$work/manifest"
 mv "$work/manifest" "$path/SHA256SUMS"
}
snapshot preview 20261217T090000Z
sh pull | grep Verified
sh pull | grep 'Verified existing'
snapshot production 20261218T230000Z
sh pull | grep Verified
snapshot production 20261219T230000Z
sh pull | grep Verified
test 'share/production/20261218T230000Z/images.tar.zst.enc' -ef 'share/production/20261219T230000Z/images.tar.zst.enc'
test -s share/production/20261219T230000Z/scripts/publish.sh
test 'share/production/20261218T230000Z/contract-files/test file' -ef 'share/production/20261219T230000Z/contract-files/test file'
snapshot production 20261220T230000Z
echo junk > remote/production/20261220T230000Z/database.dump
if sh pull; then exit 1; fi
test ! -e share/production/20261220T230000Z
test -d share/production/20261219T230000Z
echo 'PASS: fresh, repeated, linked, corrupt rejected, previous preserved'
