#!/bin/bash
# Called over the authenticated CRM SSH channel. Import and run on the server
# in a transient systemd unit, so closing the Mac cannot kill a migration.
set -Eeuo pipefail
umask 077
export PATH=/usr/sbin:/usr/bin:/sbin:/bin LC_ALL=C.UTF-8 GIT_TERMINAL_PROMPT=0
unset DOCKER_CONTEXT DOCKER_HOST COMPOSE_FILE COMPOSE_PROJECT_NAME GIT_DIR GIT_INDEX_FILE GIT_WORK_TREE
root=/var/www/LandLordService
inbox=/home/igor/.lls-remote
project=landlordservice-prod
die(){ echo "Остановлено. $*" >&2; exit 1; }
as_igor(){ runuser -u igor -- "$@"; }
dc(){ docker compose --env-file .env.production -f compose.production.yaml -p "$project" "$@"; }
[[ $EUID == 0 && $(hostname -s) == lls && $(uname -m) == x86_64 ]] || die 'Требуется сервер CRM.'
[[ $(cat /sys/class/net/enp1s0/address) == 00:55:7b:b5:7d:f7 ]] || die 'Другой сервер.'
[[ $# == 2 && $1 =~ ^[0-9a-f]{64}$ && $2 =~ ^[0-9a-f]{64}$ ]] || die 'Нет контрольных сумм.'
cd "$inbox"
[[ $(pwd -P) == "$inbox" ]] || die 'Проверьте каталог доставки.'
printf '%s  receive.sh\n' "$1" | sha256sum --quiet -c -
if [[ -z ${INVOCATION_ID:-} || ${LLS_REMOTE_JOB:-} != "$2" ]]; then
    log=$(mktemp /var/log/lls-remote.XXXXXXXX)
    echo "Журнал на сервере $log"
    systemd-run --quiet --wait --collect --unit="lls-remote-${log##*.}" \
        --property="StandardOutput=append:$log" --property=StandardError=inherit \
        --setenv="LLS_REMOTE_JOB=$2" /bin/bash "$inbox/receive.sh" "$1" "$2" &
    task=$!
    tail -n +1 --pid="$task" -f "$log"
    wait "$task"
    exit
fi
exec 8<>/home/igor/.lls-publish.lock
flock -n 8 || die 'Идёт другая публикация.'
exec 9<>/var/backups/lls/backup.lock
flock -n 9 || die 'Идёт резервирование.'
test ! -e /var/backups/lls/restart.json || die 'Не завершено восстановление после копирования.'
echo 'Проверяю SHA-256 перед импортом'
printf '%s  SHA256SUMS\n' "$2" | sha256sum --quiet -c -
sha256sum --strict -c SHA256SUMS
base=$(sed -n 1p revision)
rev=$(sed -n 2p revision)
[[ $base =~ ^[0-9a-f]{40}$ && $rev =~ ^[0-9a-f]{40}$ ]] || die 'Неверная ревизия.'
cd "$root"
[[ $(pwd -P) == "$root" && ! -L .env.production && -s .env.production ]] || die 'Проверьте корень CRM.'
test ! -e var/production/deploy.lock || die 'Занята блокировка bin/deploy.'
[[ $(as_igor git rev-parse HEAD) == "$base" && $(as_igor git branch --show-current) == main ]] || die 'Версия на сервере изменилась.'
[[ $(as_igor git remote get-url origin) == https://github.com/garikgsi/land_lord_service.git ]] || die 'Неизвестный origin.'
changes=$(as_igor git status --porcelain)
[[ -z $changes ]] || die 'Есть локальные изменения.'
if [[ $base != "$rev" ]]; then
    as_igor git bundle verify "$inbox/changes.bundle"
    as_igor git fetch --no-tags --no-recurse-submodules "$inbox/changes.bundle" refs/remotes/origin/main
    [[ $(as_igor git rev-parse FETCH_HEAD) == "$rev" ]] || die 'Ревизия архива не совпала.'
    as_igor git merge-base --is-ancestor "$base" "$rev" || die 'Недопустимое изменение истории.'
fi
protected=$(as_igor git ls-tree -r --name-only "$rev" -- .env.production var)
[[ -z $protected ]] || die 'Затронуты защищённые пути.'
preview=$(docker ps -aq --filter label=com.docker.compose.project=lls-preview)
[[ -z $preview ]] || die 'Обнаружен preview.'
db=$(dc ps -q database)
[[ -n $db && $db != *$'\n'* ]] || die 'Нужна одна рабочая БД.'
[[ $(docker inspect -f '{{.State.Health.Status}}' "$db") == healthy ]] || die 'БД не готова.'
mount=$(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/var/lib/postgresql"}}{{.Source}}{{end}}{{end}}' "$db")
[[ $mount == "$root/var/production/postgresql" && -s "$mount/18/docker/PG_VERSION" ]] || die 'Проверьте том PostgreSQL.'
dc exec -T database sh -ec 'psql -XAt -U "$POSTGRES_USER" -d "$POSTGRES_DB" -v ON_ERROR_STOP=1 -c "SELECT EXISTS(SELECT 1 FROM doctrine_migration_versions)"' | grep -Fxq t
for service in php nginx; do
    echo "Импортирую $service для $rev"
    docker image load -i "$inbox/$service.tar"
    expected=$(cat "$inbox/$service.id")
    [[ $expected =~ ^sha256:[0-9a-f]{64}$ ]] || die 'Неизвестный ID образа.'
    actual=$(docker image inspect -f '{{.Id}} {{.Os}}/{{.Architecture}} {{index .Config.Labels "org.opencontainers.image.revision"}}' "lls-transfer-$service:$rev")
    [[ $actual == "$expected linux/amd64 $rev" ]] || die "Не совпал образ $service."
done
if [[ $rev != "$base" ]]; then
    (umask 022; as_igor git merge --ff-only --no-overwrite-ignore "$rev")
    as_igor git update-ref refs/remotes/origin/main "$rev"
fi
[[ $(as_igor git rev-parse HEAD) == "$rev" ]] || die 'Не совпал HEAD.'
dc config --format json | python3 -c '
import json,sys
cfg=json.load(sys.stdin)["services"]
for name, s in (("php","php"),("notifications","php"),("nginx","nginx")):
    if cfg[name]["image"] != "landlordservice-prod-"+s+":production":
        raise SystemExit("Unexpected Compose image")
if cfg["database"]["image"] != sys.argv[1]:
    raise SystemExit("Database image change requires separate maintenance")
' "$(docker inspect -f '{{.Config.Image}}' "$db")"
/bin/sh "$inbox/runner" --prebuilt "$rev" --check
echo "Начинаю публикацию $rev. При ошибке автоматического отката БД нет."
/bin/sh "$inbox/runner" --prebuilt "$rev"
for service in php nginx notifications; do
    kind=$service
    if [[ $service == notifications ]]; then kind=php; fi
    actual=$(docker inspect -f '{{.State.Running}} {{.Image}}' "$(dc ps -q "$service")")
    [[ $actual == "true $(cat "$inbox/$kind.id")" ]] || die "Проверьте $service."
done
[[ $(dc ps -q database) == "$db" ]] || die 'Изменился контейнер PostgreSQL.'
dc exec -T nginx wget -qO- http://127.0.0.1/api/healthz | python3 -c 'import json,sys;sys.exit(json.load(sys.stdin).get("status")!="ok")'
for _ in {1..20}; do
    workers=$(docker top "$(dc ps -q notifications)" -eo pid,args | grep -c 'messenger:consume scheduler_default' || true)
    if [[ $workers == 1 ]]; then echo "CRM и планировщик работают, релиз $rev"; exit 0; fi
    sleep 2
done
die 'Не подтверждён запуск единственного обработчика.'
