#!/bin/bash
# LLS recovery. Use the trusted copy of this script from the administrator kit.
set -euo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin LC_ALL=C.UTF-8
unset DOCKER_HOST DOCKER_CONTEXT COMPOSE_FILE COMPOSE_PROJECT_NAME
umask 077
exec python3 -I - "$@" <<'PY'
import contextlib, argparse, datetime, fcntl, hashlib, json, os, pwd, re, shutil, stat
import subprocess as sp
import sys, tarfile, tempfile, time
from pathlib import Path

PROD = "landlordservice-prod"
ROOT = Path("/var/www/LandLordService")
REDIR = Path("/opt/lls-redirect")
BACKUPS = Path("/var/backups/lls")
SCRIPT = Path("/usr/local/sbin")
UNITS = ("lls-backup.service", "lls-backup.timer", "lls-backup-resume.service")


def require(ok, message):
    if not ok:
        raise SystemExit(message)


def cmd(*args):
    return sp.check_output(args, text=True).strip()


def docker(*args):
    return cmd("docker", *args)


def sha(path):
    with path.open("rb") as f:
        return hashlib.file_digest(f, "sha256").hexdigest()


def verify(snap):
    manifest = snap / "SHA256SUMS"
    require(manifest.is_file() and not manifest.is_symlink(), "Нет SHA256SUMS")
    wanted = {}
    for line in manifest.read_text().splitlines():
        m = re.fullmatch(r"([a-f0-9]{64})  \./(.+)", line)
        require(m and m[2] not in wanted, "Ошибка формата SHA256SUMS")
        wanted[m[2]] = m[1]
    require({"LLS.tar.zst.enc", "images.tar.zst.enc", "snapshot.json", "restore.sh"} <= set(wanted),
            "Нужна полная холодная копия версии 2")
    for p in snap.rglob("*"):
        require(not p.is_symlink(), "Обнаружена символическая ссылка")
        if p == manifest or p.is_dir():
            continue
        name = str(p.relative_to(snap))
        require(p.is_file() and wanted.pop(name, None) == sha(p), "Ошибка состава или SHA-256")
    require(not wanted, "В комплекте не хватает файлов")
    print("SHA-256 OK", flush=True)


def unpack(snap, key, work):
    archive = work / "cold.zst"
    decrypt(snap / "LLS.tar.zst.enc", key, archive)
    out = work / "contents"
    out.mkdir()
    with sp.Popen(["zstd", "-qd", "-c", archive], stdout=sp.PIPE) as stream:
        try:
            with tarfile.open(fileobj=stream.stdout, mode="r|") as tf:
                for m in tf:
                    part = Path(m.name)
                    require(not part.is_absolute() and ".." not in part.parts and
                            (m.isdir() or m.isreg()), "Недопустимый путь или тип файла")
                    path = out / part
                    if m.isdir():
                        path.mkdir(parents=True, exist_ok=True)
                    else:
                        path.parent.mkdir(parents=True, exist_ok=True)
                        with path.open("xb") as f, tf.extractfile(m) as source:
                            shutil.copyfileobj(source, f)
                        os.utime(path, (m.mtime, m.mtime))
                    if part.parts[:3] == ("release", "var", "production"):
                        os.chown(path, m.uid, m.gid)
                    path.chmod(m.mode & 0o777)
            while stream.stdout.read(1024*1024):
                pass
        finally:
            stream.stdout.close()
        require(stream.wait() == 0, "Ошибка распаковки zstd")
    archive.unlink()
    info = json.loads((out / "snapshot.json").read_text())
    require(info == json.loads((snap / "snapshot.json").read_text()) and info.get("format") == 2,
            "Различаются метаданные архива")
    require(info["project"] in (PROD, "lls-preview"), "Неизвестный проект")
    require(sha(snap / "images.tar.zst.enc") == info["image_sha256"], "Другой комплект образов")
    for n in ("lls-backup", "restore.sh", "publish.sh", "deploy"):
        require(sha(out/"scripts"/n) == sha(snap/"scripts"/n), "Другая версия скриптов")
    require(sha(out/"scripts/restore.sh") == sha(snap/"restore.sh"), "Не совпадает restore.sh")
    require(sha(out/"scripts/deploy") == sha(out/"release/bin/deploy"), "Не совпадает deploy")
    for name in ("database.dump", "settings.cms"):
        require(sha(out/name) == sha(snap/name), "Не совпадает логический комплект")
    data = out/"release/var/production"
    for name in ("avatars", "contract-files", "mobile"):
        paths = [p for p in (data/name).rglob("*") if p.is_file()]
        require(len(paths) == info["files"][name] and (data/name).is_dir(), "Ошибка комплекта файлов")
        for p in paths:
            require(sha(p) == sha(snap/p.relative_to(data)), "Различаются вложения")
    return out, info


def decrypt(src, key, dest):
    sp.run(["openssl", "cms", "-decrypt", "-binary", "-inform", "DER", "-inkey", key,
            "-in", src, "-out", dest], check=True)


def ensure_images(snap, key, info, work):
    ids = info["images"]
    require(set(ids) == {"php", "nginx", "database", "redirect"} and
            all(re.fullmatch(r"sha256:[a-f0-9]{64}", v) for v in ids.values()), "Ошибка списка образов")
    bundle=work/"images.zst"
    decrypt(snap/"images.tar.zst.enc", key, bundle)
    sp.run(["zstd", "-tq", bundle],check=True)
    if any(sp.run(["docker","image","inspect",i],stdout=sp.DEVNULL,stderr=sp.DEVNULL).returncode
           for i in ids.values()):
        with sp.Popen(["zstd","-qdc",bundle],stdout=sp.PIPE) as stream:
            try:
                sp.run(["docker","image","load"],stdin=stream.stdout,check=True)
            finally:
                stream.stdout.close()
            require(stream.wait()==0,"Ошибка чтения образов")
    bundle.unlink()
    for image in ids.values():
        require(docker("image","inspect","-f","{{.Id}}",image)==image, "Не совпал ID образа")


def test_cluster(out, info):
    cluster = out / "release/var/production/postgresql"
    pg=cluster/"18/docker"
    require((pg/"PG_VERSION").read_text().strip()=="18" and not (pg/"postmaster.pid").exists(),
            "Требуется остановленный PostgreSQL 18")
    user, database = info["db_identity"]
    require(all(re.fullmatch(r"[a-zA-Z0-9_][a-zA-Z0-9_.-]*", v) for v in (user,database)),
            "Проверьте имена базы и роли")
    cid = docker("run","-d","--pull=never","--network=none","--mount",
                 f"type=bind,src={cluster},dst=/var/lib/postgresql",
                 info["images"]["database"], "postgres", "-c", "listen_addresses=")
    try:
        for _ in range(90):
            if sp.run(["docker","exec",cid,"pg_isready","-q","-U",user,"-d",database],
                      stdout=sp.DEVNULL,stderr=sp.DEVNULL).returncode==0:
                break
            time.sleep(1)
        else:
            raise RuntimeError("Восстановленная БД не запустилась")
        counts = docker("exec",cid,"psql","-XAt","-U",user,"-d",database,"-v","ON_ERROR_STOP=1",
                        "-c","SELECT (SELECT count(*) FROM users),(SELECT count(*) FROM objects),"
                        "(SELECT count(*) FROM contracts),(SELECT count(*) FROM fileables),"
                        "(SELECT count(*) FROM doctrine_migration_versions)")
        require(counts==info["counts"], "Число записей не совпало")
        print("PostgreSQL 18 OK", counts, flush=True)
    finally:
        docker("stop","-t","120",cid)
        result=docker("inspect","-f","{{.State.ExitCode}}",cid)
        docker("rm",cid)
        require(result=="0" and not (pg/"postmaster.pid").exists(), "БД завершилась с ошибкой")


def compose(root, project, *args):
    if project==PROD:
        config=["--env-file",str(root/".env.production"),"-f",str(root/"compose.production.yaml")]
    else:
        config=["-f",str(root/"compose.yaml")]
    return docker("compose","--project-directory",str(root),"-p",project,*config,*args)


def prepare(out, info):
    root=out/"release"
    cfg=json.loads(compose(root,PROD,"config","--format","json"))
    services=cfg["services"]
    require(set(services)=={"php","nginx","database","notifications"}, "Неожиданный Compose")
    ports=services["nginx"]["ports"]
    require(len(ports)==1 and ports[0].get("host_ip")=="192.168.88.243" and
            str(ports[0].get("published"))=="18081","Проверьте HTTP_BIND и HTTP_PORT")
    volumes={(n,m["target"]):m["source"] for n,v in services.items() for m in v.get("volumes",[])}
    for service,inside,folder in (("database","/var/lib/postgresql","postgresql"),
          ("php","/app/var/avatars","avatars"),("php","/app/var/contract-files","contract-files"),
          ("nginx","/srv/mobile","mobile")):
        require(volumes.get((service,inside))==str(root/"var/production"/folder), "Проверьте пути данных")
    for service in services.values():
        for m in service.get("volumes",[]):
            require(m["type"]=="bind" and Path(m["source"]).resolve().is_relative_to(root/"var/production"),
                    "Неожиданное монтирование")
    require(not services["database"].get("ports"),"Опубликован порт БД")
    require(services["notifications"]["image"]==services["php"]["image"],"Не совпадают образы PHP")
    tags={n:services[n]["image"] for n in ("php","nginx","database")}
    if (root/"var/production/preload").is_dir():
        sp.run(["sha256sum","--quiet","-c","var/production/preload/release.sha256"],cwd=root,check=True)
    for n,t in tags.items():
        require(re.fullmatch(r"[a-zA-Z0-9][a-zA-Z0-9_.:/-]*", t), "Неожиданный тег")
    require(len(set(tags.values()))==3, "Повторяющийся тег")
    alias="lls-restored-redirect:"+info["images"]["redirect"][7:19]
    redir=out/"redirect"
    redir.mkdir()
    shutil.copyfile(out/"support/nginx.conf",redir/"nginx.conf")
    (redir/"nginx.conf").chmod(0o644)
    text=(out/"support/compose.yaml").read_text()
    text, num=re.subn(r"(?m)^(    image: ).+$",lambda m:m[1]+alias,text)
    require(num==1,"Проверьте образ редиректа")
    (redir/"compose.yaml").write_text(text)
    compose(redir,"lls-https-redirect","config","--quiet")
    tags["redirect"]=alias
    return tags


def install_file(src, dest, mode, owner="root"):
    sp.run(["install","-o",owner,"-g",owner,"-m",mode,src,dest],check=True)


def install_tools(out):
    support=out/"support"
    tools=out/"scripts"
    for name in ("lls-backup","restore.sh"):
        install_file(tools/name,SCRIPT/name,"700")
    install_file(tools/"publish.sh",Path("/home/igor/publish.sh"),"700","igor")
    for name in UNITS:
        install_file(support/name,Path("/etc/systemd/system")/name,"644")
    Path("/etc/lls-backup").mkdir(mode=0o700,exist_ok=True)
    install_file(support/"restore.crt",Path("/etc/lls-backup/restore.crt"),"600")
    try:
        reader=pwd.getpwnam("llsbackup")
    except KeyError:
        sp.run(["useradd","--system","--user-group","--home-dir","/var/lib/llsbackup",
                "--no-create-home","--shell","/bin/dash","llsbackup"],check=True)
        reader=pwd.getpwnam("llsbackup")
    require(reader.pw_dir=="/var/lib/llsbackup" and reader.pw_shell=="/bin/dash"
            and cmd("passwd","-S","llsbackup").split()[1]=="L","Проверьте запись llsbackup")
    home=Path(reader.pw_dir)
    for path in (home,home/".ssh",BACKUPS,BACKUPS/"ready",BACKUPS/"ready/preview",BACKUPS/"ready/production"):
        sp.run(["install","-d","-o","root","-g","llsbackup","-m","710" if path==BACKUPS else "750",path],check=True)
    auth=home/".ssh/authorized_keys"
    source=support/"nas.authorized_keys"
    require(re.fullmatch(r'from="192\.168\.88\.36",restrict,command="/usr/bin/rrsync -ro /var/backups/lls/ready" ssh-ed25519 [A-Za-z0-9+/]{68} LLS-NAS\n?',source.read_text()),
            "Недопустимое правило NAS")
    if auth.exists():
        require(auth.read_bytes()==source.read_bytes(),"Проверьте расхождение ключей NAS")
    else:
        sp.run(["install","-m","640","-o","root","-g","llsbackup",source,auth],check=True)
    cmd("systemctl","daemon-reload")
    cmd("systemctl","enable","lls-backup-resume.service")


def apply(out, info, tags):
    require(info["project"]==PROD and not (out/"PREVIEW_ONLY").exists(),"Нельзя применить preview")
    require("192.168.88.243/24" in cmd("ip","-4","-br","addr"),"Проверьте LAN-адрес")
    require(pwd.getpwnam("igor").pw_dir=="/home/igor","Сначала создайте igor")
    require(cmd("hostname","-s")=="lls", "Требуется имя хоста lls")
    for x in ("docker","rrsync","rsync","git","zstd","openssl","curl","flock"):
        require(shutil.which(x), "Нет команды "+x)
    require(not (ROOT.exists() and ROOT.stat().st_dev!=out.stat().st_dev), "Другой раздел /var/www")
    require(not docker("ps","-aq","--filter","label=com.docker.compose.project=lls-preview"),"Есть preview")
    require(not (BACKUPS/"restart.json").exists() and not (ROOT/"var/production/deploy.lock").exists(),
            "Завершите резервирование и публикацию")
    require(not ROOT.is_symlink() and not REDIR.is_symlink(), "Недопустимая ссылка")
    for base in (ROOT,REDIR):
        require(not base.exists() or not os.path.ismount(base), "Каталог релиза должен допускать переименование")
    new=out/"release"
    if (out/"main.bundle").exists():
        sp.run(["git","init","-q","-b","main",new],check=True)
        cmd("git","-C",new,"fetch",out/"main.bundle","refs/heads/main")
        cmd("git","-C",new,"update-ref","refs/heads/main","FETCH_HEAD")
        cmd("git","-C",new,"read-tree","HEAD")
        cmd("git","-C",new,"remote","add","origin","https://github.com/garikgsi/land_lord_service.git")
        sp.run(["git","-C",new,"ls-files","-d","-z"],stdout=(out/"missing").open("wb"),check=True)
        with (out/"missing").open("rb") as files:
            sp.run(["git","-C",new,"checkout-index","-z","--stdin"],stdin=files,check=True)
    for f in [new,*new.rglob("*")]:
        if not f.relative_to(new).parts[:2]==("var","production"):
            if f.is_symlink(): raise RuntimeError("Проверьте ссылки в релизе")
            shutil.chown(f,"igor","igor")
    if (new/"var/production/preload").is_dir():
        for f in [new/"var/production/preload",*(new/"var/production/preload").iterdir()]:
            shutil.chown(f,"igor","igor")
    new.chmod(0o750)
    for d in [new/"var",new/"var/production"]:
        shutil.chown(d,"igor","igor")
        d.chmod(0o700)
    for name in ("avatars","contract-files"):
        p=new/"var/production"/name
        for f in [p,*p.rglob("*")]:
            os.chown(f,33,33)
            f.chmod(0o700 if f.is_dir() else 0o600)
    secrets=new/"var/production/secrets"
    if secrets.is_dir():
        for f in [secrets,*secrets.iterdir()]:
            os.chown(f,0,33)
            f.chmod(0o750 if f.is_dir() else 0o640)
    mobile=new/"var/production/mobile"
    for f in [mobile,*mobile.rglob("*")]:
        f.chmod(0o755 if f.is_dir() else 0o644)
    require(all((new/"var/production"/n).is_dir() for n in ("postgresql","avatars","contract-files","mobile")),"Неполные данные")
    stamp=datetime.datetime.now().strftime("%Y%m%d-%H%M%S")
    saved=Path("/var/backups")/("lls-before-restore-"+stamp)
    saved.mkdir(mode=0o700)
    print("Путь для отката:",saved,flush=True)
    oldtags={}
    for tag in tags.values():
        p=sp.run(["docker","image","inspect","-f","{{.Id}}",tag],capture_output=True,text=True)
        if p.returncode==0: oldtags[tag]=p.stdout.strip()
    (saved/"images.json").write_text(json.dumps(oldtags))
    for f in [SCRIPT/"lls-backup",SCRIPT/"restore.sh",Path("/home/igor/publish.sh"),
              Path("/etc/lls-backup/restore.crt"),*(Path("/etc/systemd/system")/k for k in UNITS)]:
        if f.is_file():shutil.copy2(f,saved/f.name)
    if sp.run(["systemctl","is-active","--quiet","lls-backup.timer"]).returncode==0:
        cmd("systemctl","stop","lls-backup.timer")
    require(sp.run(["systemctl","is-active","--quiet","lls-backup.service"]).returncode!=0,"Резервирование ещё идёт")
    if not ROOT.parent.exists():
        ROOT.parent.mkdir(parents=True)
        ROOT.parent.chmod(0o755)
    old=ROOT.with_name("LandLordService.before-"+stamp)
    oldredir=REDIR.with_name("lls-redirect.before-"+stamp)
    require(not old.exists() and not oldredir.exists(),"Уже есть каталог отката")
    print("Прежние каталоги:",old,oldredir,flush=True)
    (saved/"paths.txt").write_text(f"{old}\n{oldredir}\n")
    for project,services in ((PROD,("nginx","notifications","php","database")),("lls-https-redirect",("redirect",))):
        for service in services:
            running=docker("ps","-q","--filter","label=com.docker.compose.project="+project,
                           "--filter","label=com.docker.compose.service="+service).splitlines()
            if running: docker("stop","-t","120",*running)
    if ROOT.exists():
        ROOT.rename(old)
        old.chmod(0o700)
    try:
        new.rename(ROOT)
    except BaseException:
        if old.exists():old.rename(ROOT)
        raise
    if REDIR.exists():REDIR.rename(oldredir)
    shutil.copytree(out/"redirect",REDIR)
    for n,t in tags.items():docker("image","tag",info["images"][n],t)
    install_tools(out)
    def up(service):
        compose(ROOT,PROD,"up","-d","--force-recreate","--no-deps","--no-build","--pull","never",
                "--wait","--wait-timeout","120",service)
    for service in ("database","php","nginx"): up(service)
    compose(REDIR,"lls-https-redirect","up","-d","--force-recreate","--no-build","--pull","never","--wait")
    result=json.loads(compose(ROOT,PROD,"exec","-T","nginx","wget","-qO-","http://127.0.0.1/api/healthz"))
    require(result.get("status")=="ok","Ошибка проверки API")
    print("Проверьте CRM, вход и вложения. До подтверждения запись должна быть закрыта.",flush=True)
    with open("/dev/tty","r") as tty:
        print("Введите START для запуска единственного планировщика и таймера:",flush=True)
        require(tty.readline().strip()=="START","Планировщик и таймер оставлены выключенными")
    up("notifications")
    cmd("systemctl","enable","--now","lls-backup.timer")
    print("LLS восстановлен. Проверьте доступ и следующее задание NAS.")


def main():
    parser=argparse.ArgumentParser(description="LLS: проверить или восстановить выбранный каталог")
    parser.add_argument("snapshot",type=Path)
    parser.add_argument("key",type=Path)
    parser.add_argument("--apply",action="store_true")
    args=parser.parse_args()
    require(os.geteuid()==0,"Используйте sudo")
    lock=open("/run/lls-restore-91.lock","a")
    fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
    snap=args.snapshot.resolve(strict=True)
    key=args.key.resolve(strict=True)
    require(key.is_file() and not key.is_relative_to(snap),"Ключ должен храниться отдельно")
    verify(snap)
    with tempfile.TemporaryDirectory(dir="/var",prefix="lls-restore-") as tmp:
        work=Path(tmp)
        out,info=unpack(snap,key,work)
        if args.apply:
            require(info["project"]==PROD and not (out/"PREVIEW_ONLY").exists(),"Нельзя применить preview")
        ensure_images(snap,key,info,work)
        test_cluster(out,info)
        tags=prepare(out,info)
        if args.apply:
            print("Закройте запись и убедитесь, что нет второго активного сервера.",flush=True)
            print("Введите RESTORE для замены рабочего проекта на этом сервере:",flush=True)
            with open("/dev/tty","r") as tty:
                require(tty.readline().strip()=="RESTORE","Отменено")
            with contextlib.ExitStack() as locks:
                for name in (Path("/home/igor/.lls-publish.lock"),BACKUPS/"backup.lock"):
                    if name.parent.is_dir():
                        fd=os.open(name,os.O_CREAT|os.O_WRONLY|os.O_NOFOLLOW,0o600)
                        locks.callback(os.close,fd)
                        if name.name==".lls-publish.lock":
                            os.fchown(fd,pwd.getpwnam("igor").pw_uid,pwd.getpwnam("igor").pw_gid)
                        fcntl.flock(fd,fcntl.LOCK_EX|fcntl.LOCK_NB)
                apply(out,info,tags)
        else:
            print("Проверка завершена. Рабочие контейнеры не заменялись.",flush=True)


if __name__=="__main__":
    main()
PY
