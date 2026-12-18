#!/bin/bash
# macOS Bash 3.2. The only deployment target is the pinned CRM SSH alias.
set -Eeuo pipefail
umask 077
cd -P -- "$(dirname -- "$0")"
root=$PWD
url=https://github.com/garikgsi/land_lord_service.git
dest=/home/igor/.lls-remote
remote_root=/var/www/LandLordService
ssh_cmd=(ssh -o BatchMode=yes -o StrictHostKeyChecking=yes -o ConnectTimeout=12
         -o ServerAliveInterval=20 -o ServerAliveCountMax=6)
mode=publish
fail(){ echo "Остановлено. $*" >&2; exit 1; }
log(){ printf '\n[%s] %s\n' "$(date '+%H:%M:%S')" "$*"; }
usage(){
    cat <<'HELP'
./remote-publish.sh               Собрать origin/main на Mac и опубликовать на CRM с миграциями
./remote-publish.sh --check       Проверить доступ и ревизии без публикации
./remote-publish.sh --build-only  Собрать и проверить образы на Mac без связи с CRM
Все режимы используют main с GitHub. Локальные правки в релиз не входят.
HELP
}
[[ $# -le 1 ]] || { usage; exit 2; }
case "${1-}" in
    '') [[ $# -eq 0 ]] || exit 2 ;;
    --check) mode=check ;;
    --build-only) mode=build ;;
    -h|--help) usage; exit ;;
    *) usage; exit 2 ;;
esac
export GIT_TERMINAL_PROMPT=0
unset GIT_DIR GIT_WORK_TREE GIT_INDEX_FILE
for tool in git docker python3 shasum; do command -v "$tool" >/dev/null || fail "Нужен $tool"; done
[[ $(git rev-parse --show-toplevel) == "$root" ]] || fail 'Запускайте из проекта LLS.'
[[ $(git remote get-url origin) == "$url" ]] || fail 'Неизвестный origin.'
[[ $(docker context show) == desktop-linux ]] || fail 'Выберите локальный контекст Docker Desktop desktop-linux.'
[[ -z ${DOCKER_HOST:-} ]] || fail 'Снимите переопределение DOCKER_HOST для локальной сборки.'
[[ $(docker info --format '{{.OSType}}') == linux ]] || fail 'Запустите Docker Desktop.'
docker buildx version >/dev/null
log 'Проверяю main на Mac'
git -c http.lowSpeedTime=45 -c http.lowSpeedLimit=100 fetch --no-tags --no-recurse-submodules origin \
    refs/heads/main:refs/remotes/origin/main
rev=$(git rev-parse --verify 'refs/remotes/origin/main^{commit}')
[[ $rev =~ ^[0-9a-f]{40}$ ]] || fail 'Неизвестная ревизия.'
echo "Релиз $rev"
protected=$(git ls-tree -r --name-only "$rev" -- .env.production var)
[[ -z $protected ]] || fail 'В main попали защищённые пути.'
[[ $(git rev-parse HEAD) == "$rev" ]] && git diff --quiet HEAD -- || \
    echo 'Внимание. Публикуется только origin/main, локальные изменения пропускаются.'
if [[ $mode != build ]]; then
    for tool in ssh rsync; do command -v "$tool" >/dev/null || fail "Нужен $tool"; done
    log 'Проверяю SSH, рабочую копию CRM и конфигурацию'
    base=$("${ssh_cmd[@]}" lls "cd $remote_root && bash -se" <<'PROBE'
set -eu
test "$(hostname -s)" = lls
test "$(id -un)" = igor
test "$(uname -m)" = x86_64
test "$(cat /sys/class/net/enp1s0/address)" = 00:55:7b:b5:7d:f7
test "$(git remote get-url origin)" = https://github.com/garikgsi/land_lord_service.git
test "$(git branch --show-current)" = main
changes=$(git status --porcelain --untracked-files=normal)
test -z "$changes"
test ! -e var/production/deploy.lock
test -s .env.production
command -v rsync >/dev/null
command -v systemd-run >/dev/null
docker compose --env-file .env.production -f compose.production.yaml config --quiet
git rev-parse HEAD
PROBE
    ) || fail 'CRM не готова. Проверьте ssh lls, git status и блокировку публикации.'
    [[ $base =~ ^[0-9a-f]{40}$ ]] || fail 'Не удалось определить ревизию CRM.'
    git merge-base --is-ancestor "$base" "$rev" || fail 'Ветка CRM не допускает fast-forward.'
    echo "CRM $base"
    if [[ $mode == check ]]; then
        python3 bin/check-production
        echo 'Проверка пройдена. Права sudo и состояние Docker на CRM проверяются при публикации.'
        exit 0
    fi
fi

mkdir -p "$root/var"
work=$(mktemp -d "$root/var/remote-publish.XXXXXXXX")
builder="lls-mac-$(basename "$work" | tr '[:upper:]' '[:lower:]' | tr . -)"
created=0
buildkit=moby/buildkit:buildx-stable-1
# Only remove a helper image that this execution pulled for its own builder.
had_buildkit=unknown
drop_builder(){
    if [[ $created == 1 ]]; then
        local helper unused current
        helper=$(docker inspect -f '{{.Image}}' "buildx_buildkit_${builder}0" 2>/dev/null || true)
        docker buildx rm --force "$builder" >/dev/null || return 1
        created=0
        if [[ -z $had_buildkit && -n $helper ]]; then
            current=$(docker image inspect -f '{{.Id}}' "$buildkit" 2>/dev/null || true)
            if [[ $current == "$helper" ]]; then
                unused=$(docker ps -aq --filter "ancestor=$helper") || return 0
                if [[ -z $unused ]]; then
                    docker image rm --no-prune "$buildkit" >/dev/null || echo "Остался образ $buildkit" >&2
                fi
            fi
        fi
    fi
}
cleanup(){
    local rc=$?
    trap - EXIT
    drop_builder || echo "Проверьте временный сборщик $builder" >&2
    if [[ $work == "$root"/var/remote-publish.???????? ]]; then
        rm -rf -- "$work" || echo "Проверьте временный каталог $work" >&2
    fi
    exit "$rc"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
trap 'exit 129' HUP

had_buildkit=$(docker image ls --quiet "$buildkit")
log 'Создаю временный сборщик Linux amd64'
docker buildx create --driver docker-container --driver-opt "image=$buildkit" --name "$builder" >/dev/null
created=1
for service in php nginx; do
    log "Собираю $service"
    git archive --format=tar "$rev" Dockerfile.production .dockerignore backend frontend docker |
        docker buildx build --builder "$builder" --platform linux/amd64 --provenance=false \
        --target "$service" --label "org.opencontainers.image.revision=$rev" \
        --tag "lls-transfer-$service:$rev" --file Dockerfile.production \
        --output "type=docker,dest=$work/$service.tar" -
done
drop_builder
log 'Проверяю платформу, ревизию и содержимое архивов'
python3 - "$work" "$rev" <<'PY'
import json, sys, tarfile, hashlib
from pathlib import Path
out, rev = Path(sys.argv[1]), sys.argv[2]
for name in ("php","nginx"):
    path = out / (name+".tar")
    with tarfile.open(path) as t:
        record, = json.load(t.extractfile("manifest.json"))
        tags = [s.removeprefix("docker.io/library/") for s in record["RepoTags"]]
        config = t.extractfile(record["Config"]).read()
        image = json.loads(config)
        if (tags != ["lls-transfer-"+name+":"+rev] or image["os"] != "linux" or
            image["architecture"] != "amd64" or not record["Layers"] or
            image["config"]["Labels"]["org.opencontainers.image.revision"] != rev):
            raise SystemExit("Ошибка проверки образа "+name)
        for layer in record["Layers"]:
            if not t.getmember(layer).isfile():
                raise SystemExit("Неверный тип слоя")
        (out/(name+".id")).write_text("sha256:"+hashlib.sha256(config).hexdigest()+"\n")
        print(name, path.stat().st_size//1048576, "MiB")
PY
if [[ $mode == build ]]; then
    echo 'Сборка проверена. Временные архивы удаляются, отправки на CRM нет.'
    exit 0
fi

log 'Готовлю перенос ревизии без доступа CRM к GitHub'
if [[ $base != "$rev" ]]; then
    git bundle create "$work/changes.bundle" refs/remotes/origin/main "^$base"
    git bundle verify "$work/changes.bundle" >/dev/null
else
    : > "$work/changes.bundle"
fi
# The first supported main predates --prebuilt. Pin both sides of that transition.
runner=$(git show "$rev:bin/deploy" | shasum -a 256 | cut -d' ' -f1)
if [[ $runner == 6b96934d95be1b46c396aa461e56c665fe821dcc3620643a25a3f2e4f8fd4de3 ]]; then
    [[ $(shasum -a 256 bin/deploy | cut -d' ' -f1) == 4ac3e94fc48a3db4506482173add504b875431286bdd662bf7ab580a826db4b2 ]] ||
        fail 'Несовместимая локальная версия bin/deploy.'
    cp bin/deploy "$work/runner"
else
    git show "$rev:bin/deploy" > "$work/runner"
fi
grep -q -e '--prebuilt' "$work/runner" || fail 'Релиз не поддерживает готовые образы.'
sh -n "$work/runner"
cp ops/deploy/receive.sh "$work/receive.sh"
printf '%s\n%s\n' "$base" "$rev" > "$work/revision"
(
    cd "$work"
    shasum -a 256 revision changes.bundle runner php.id nginx.id php.tar nginx.tar > SHA256SUMS
)
manifest=$(shasum -a 256 "$work/SHA256SUMS" | cut -d' ' -f1)
receiver=$(shasum -a 256 "$work/receive.sh" | cut -d' ' -f1)
log 'Передаю по SSH. Повторный запуск использует предыдущие данные rsync'
"${ssh_cmd[@]}" lls "umask 077; test ! -L $dest && mkdir -p $dest && chmod 700 $dest"
rsync -rcz --partial-dir=.partial --progress --stats --timeout=300 \
    --rsync-path='flock -n /home/igor/.lls-publish.lock rsync' \
    -e "${ssh_cmd[*]}" "$work/" "lls:$dest/"
# A sudo prompt can remain open for a long time. Release disk space first.
rm -f -- "$work/php.tar" "$work/nginx.tar" "$work/changes.bundle"
log 'Повторно сверяю main перед переключением'
head_now=$(git -c http.lowSpeedTime=45 -c http.lowSpeedLimit=100 ls-remote --exit-code origin refs/heads/main | cut -f1)
[[ $head_now == "$rev" ]] || fail 'main изменилась во время сборки. Запустите ещё раз.'
log 'CRM запросит sudo для импорта, резервной копии и миграций'
"${ssh_cmd[@]}" -t lls "cd $dest && echo '$receiver  receive.sh' | sha256sum --quiet -c - && sudo /bin/bash $dest/receive.sh $receiver $manifest"
log 'Проверяю публичный HTTPS и БД'
python3 bin/check-production
log "Опубликован $rev"

