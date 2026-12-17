# Восстановление CRM за три шага

Если Debian или Docker уже работает, пропустите соответствующий шаг. Сохраните старый диск. Отключите прежний сервер и закройте доступ пользователей на время восстановления.

## 1. Установите Debian и пакеты

Установите Debian 13 amd64 на чистый диск. Имя компьютера — lls, пользователь — igor с sudo. Для загрузки пакетов можно временно использовать Wi-Fi или USB-адаптер.

```bash
sudo timedatectl set-timezone Europe/Moscow
sudo apt update
sudo apt install sudo openssh-server rsync git curl openssl zstd python3 \
  ca-certificates util-linux ifupdown ethtool dkms linux-headers-amd64
```

Если Debian не видит встроенную сетевую карту YT6801, выполните эти команды на чистой системе.

```bash
echo 'deb https://deb.debian.org/debian trixie-backports main' | \
  sudo tee /etc/apt/sources.list.d/lls-backports.list
sudo apt update
sudo apt install -t trixie-backports yt6801-dkms
sudo modprobe yt6801
```

Задайте проводной сети адрес 192.168.88.243/24, шлюз 192.168.88.1 и DNS 1.1.1.1. Держите внешний SSH закрытым до проверки входа по ключу и запрета пароля извне.

## 2. Установите Docker

```bash
sudo apt install docker.io docker-compose docker-buildx
sudo systemctl enable --now docker
sudo docker compose version
```

Должна появиться версия Compose v2. Образы приложения уже есть в резервной копии.

## 3. Разверните резервную копию

На Synology откройте LLSBackup/production. Выберите последнюю исправную копию до сбоя. Скопируйте всё содержимое папки этой даты в /mnt/lls. В /mnt/lls должны лежать SHA256SUMS, LLS.tar.zst.enc и images.tar.zst.enc. Папка preview служит только для проверки.

Подключите носитель владельца с ключом /mnt/key/restore.key. Откройте каталог распакованного комплекта администратора и выполните команды по очереди.

```bash
sha256sum -c SHA256SUMS
sudo bash ./restore.sh /mnt/lls /mnt/key/restore.key --apply
```

После успешной проверки введите RESTORE для замены данных. Более поздние изменения в копию не входят. Проверьте вход на https://crm.borkaborka.ru, договор и вложение.

Убедитесь, что прежний сервер выключен. Введите START для запуска заданий и бэкапов. Отключите носитель с ключом. После переустановки сверьте новый ключ SSH сервера и обновите его на Mac и в задании DSM «LLS Backup». Проверьте доступ и откройте CRM пользователям.

**Пароль llsbackup на Synology**<br>
`_________________________________________________________________`<br>
`_________________________________________________________________`

Ежедневно по Москве · 02:00 — снимок, 2 последние копии на сервере. 03:00 — Synology забирает копию и хранит её 30 дней. В LLS-last.log проверьте дату, Verified и exit=0.
