<?php

declare(strict_types=1);

use App\Kernel;
use Symfony\Component\Dotenv\Dotenv;

require 'vendor/autoload.php';

(new Dotenv())->bootEnv('.env');
$kernel = new Kernel($_SERVER['APP_ENV'], false);
$kernel->boot();
$db = $kernel->getContainer()->get('doctrine')->getConnection();

$paths = [
    'contract' => 'contract-files',
    'egrn' => 'contract-files/egrn',
    'avatar' => 'avatars',
    'fileable' => 'contract-files/fileable',
];

$hasTable = static fn (string $table): bool => (bool) $db->fetchOne('SELECT to_regclass(?) IS NOT NULL', [$table]);
$hasContractFiles = $hasTable('contract_files');
$hasEgrnFiles = $hasTable('object_egrn_files');
$hasLegacyAvatar = (bool) $db->fetchOne(
    "SELECT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = 'users'::regclass AND attname = 'avatar' AND NOT attisdropped)",
);
if ($hasContractFiles !== $hasEgrnFiles || $hasContractFiles !== $hasLegacyAvatar) {
    fwrite(STDERR, "Обнаружена неполная схема переноса файлов.\n");
    exit(1);
}

$queries = [];
$errors = 0;
if ($hasContractFiles) {
    $queries = [
        "SELECT id, 'contract' AS location, storage_name, size_bytes FROM contract_files",
        "SELECT id, 'egrn' AS location, storage_name, NULL AS size_bytes FROM object_egrn_files",
        "SELECT id, 'avatar' AS location, avatar AS storage_name, NULL AS size_bytes FROM users WHERE avatar IS NOT NULL",
    ];
    $duplicates = (int) $db->fetchOne('SELECT COUNT(*) - COUNT(DISTINCT avatar) FROM users WHERE avatar IS NOT NULL');
    if ($duplicates > 0) {
        fwrite(STDERR, "Повторяющиеся ссылки на аватары: $duplicates\n");
        $errors += $duplicates;
    }
}

if ($hasTable('fileables')) {
    $queries[] = $hasContractFiles
        ? "SELECT id, 'fileable' AS location, storage_name, size_bytes FROM fileables"
        : 'SELECT COALESCE(legacy_id, id) AS id, storage_location AS location, storage_name, size_bytes FROM fileables';
}
if ([] === $queries) {
    fwrite(STDERR, "Таблицы файлов отсутствуют.\n");
    exit(1);
}

$totals = array_fill_keys(array_keys($paths), 0);
foreach ($queries as $sql) {
    foreach ($db->iterateAssociative($sql) as $row) {
        $location = $row['location'];
        $name = $row['storage_name'];
        if (!isset($paths[$location])) {
            fwrite(STDERR, 'Неизвестное хранилище у записи '.$row['id']."\n");
            ++$errors;
            continue;
        }

        ++$totals[$location];
        $pattern = 'fileable' === $location ? '/^[a-f0-9]{48}$/D' : '/^[a-zA-Z0-9][a-zA-Z0-9._-]*$/D';
        $path = $kernel->getProjectDir().'/var/'.$paths[$location].'/'.$name;
        if (1 !== preg_match($pattern, $name) || !is_file($path) || !is_readable($path)) {
            fwrite(STDERR, "Файл {$row['id']} из {$paths[$location]} недоступен.\n");
            ++$errors;
            continue;
        }

        if (null !== $row['size_bytes'] && filesize($path) !== (int) $row['size_bytes']) {
            fwrite(STDERR, "Размер файла {$row['id']} из {$paths[$location]} отличается от записи в БД.\n");
            ++$errors;
        }
    }
}

foreach ($totals as $location => $count) {
    printf("%s — %d\n", $paths[$location], $count);
}
printf("Ошибки — %d\n", $errors);
exit(0 === $errors ? 0 : 1);
