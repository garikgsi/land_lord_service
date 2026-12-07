#!/bin/sh
set -eu

version=v0.2.51
architecture=$(dpkg --print-architecture)
case "$architecture" in
    amd64) sha256=cc232108374e8e2b537045f2d5eaa1229f619db314c3ba6a14d38b35dc0aa123 ;;
    arm64) sha256=4ae22576a78223d8ccdf5f3b3660a5cbb5288416bf0ca96afc4a36d195932b94 ;;
    *) printf 'Unsupported Supercronic architecture: %s\n' "$architecture" >&2; exit 1 ;;
esac

curl -fsSL "https://github.com/aptible/supercronic/releases/download/$version/supercronic-linux-$architecture" -o /tmp/supercronic
printf '%s  /tmp/supercronic\n' "$sha256" | sha256sum -c -
install -m 0755 /tmp/supercronic /usr/local/bin/supercronic
rm /tmp/supercronic
command -v flock >/dev/null
