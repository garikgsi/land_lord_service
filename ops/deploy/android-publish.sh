#!/usr/bin/env bash
# Called as the release owner, after the web health check.
set -Eeuo pipefail
umask 077

project=$(cd -- "${1:?project directory is required}" && pwd -P)
shift
config="$HOME/.config/lls/android-release"
tools="$project/var/android-tools"
runner="$HOME/.local/libexec/lls/android-release"
if grep -q '^def auto_release(' "$project/bin/android-release"; then
    runner="$project/bin/android-release"
fi
unset GH_TOKEN GITHUB_TOKEN
export JAVA_HOME="$tools/java" ANDROID_HOME="$tools/sdk"
export GRADLE_USER_HOME="$tools/gradle"
export PATH="$JAVA_HOME/bin:$tools/node/bin:$tools/gh/usr/bin:$PATH"
export npm_config_cache="$tools/npm-cache"
npm_tls="$HOME/.local/libexec/lls/npm-registry.cjs"
if [[ -f "$project/ops/build/npm-registry.cjs" ]]; then
    npm_tls="$project/ops/build/npm-registry.cjs"
fi
if [[ -f $npm_tls ]]; then
    export NODE_OPTIONS="${NODE_OPTIONS:+$NODE_OPTIONS }--require=$npm_tls"
fi
export LLS_ANDROID_FIREBASE="$config/google-services.json"
export LLS_KEYSTORE="$config/lls-release.p12"
export VITE_API_BASE_URL
VITE_API_BASE_URL=$(docker compose --project-directory "$project" --env-file "$project/.env.production" \
    -f "$project/compose.production.yaml" config --format json |
    python3 -c 'import json,sys; print(json.load(sys.stdin)["services"]["php"]["environment"]["APP_FRONTEND_URL"])')

if [[ "${1:-}" != --plan ]]; then
    if [[ -r "$config/key.alias" && -r "$config/signing.password" && -r "$config/key.password" && -r "$config/signer.sha256" ]]; then
        export LLS_KEY_ALIAS LLS_STORE_PASSWORD LLS_KEY_PASSWORD LLS_SIGNER_SHA256
        LLS_KEY_ALIAS=$(<"$config/key.alias")
        LLS_STORE_PASSWORD=$(<"$config/signing.password")
        LLS_KEY_PASSWORD=$(<"$config/key.password")
        LLS_SIGNER_SHA256=$(<"$config/signer.sha256")
    fi
    if [[ -r "$config/github.token" ]]; then
        export GH_TOKEN
        GH_TOKEN=$(<"$config/github.token")
    fi
fi

exec "$runner" auto --project-root "$project" "$@"
