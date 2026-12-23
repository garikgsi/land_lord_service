<?php

declare(strict_types=1);

use App\Notification\FirebaseMessaging;
use App\Service\PushDeviceService;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;

// Installed alongside release.py. The image may still contain the previous release.
require '/app/vendor/autoload.php';
require __DIR__.'/FirebaseMessaging.php';
require __DIR__.'/PushDeviceService.php';

try {
    $mode = $argv[1] ?? '';
    $parser = new DsnParser(['postgresql' => 'pdo_pgsql']);
    $db = DriverManager::getConnection($parser->parse(getenv('DATABASE_URL')));
    $db->executeStatement('SET default_transaction_read_only = on');
    if ('check' === $mode) {
        $userId = (int) $db->fetchOne(
            'SELECT id FROM users WHERE email = ? AND active AND NOT blocked',
            [mb_strtolower(trim(stream_get_contents(STDIN)))]
        );
        if ($userId < 1) {
            fwrite(STDERR, "No active account matches the recipient.\n");
            exit(1);
        }
        $revision = str_repeat('0', 40);
        $body = 'Проверка конфигурации';
    } elseif ('send' === $mode && 5 === $argc && ctype_digit($argv[2]) && preg_match('/^[a-f0-9]{40}$/D', $argv[3])) {
        [, , $userId, $revision, $body] = $argv;
        $userId = (int) $userId;
    } else {
        exit(2);
    }

    $devices = (new PushDeviceService($db))->forActiveUser($userId);
    $firebase = new FirebaseMessaging(getenv('FCM_CREDENTIALS'));
    if (!$firebase->configured()) {
        fwrite(STDERR, "FCM configuration unavailable.\n");
        exit(1);
    }
    $accepted = 0;
    foreach ($devices as $token) {
        try {
            if ($firebase->sendBuildResult($token, $revision, $body, 'check' === $mode)) {
                ++$accepted;
            }
        } catch (Throwable) {
            // Continue with other devices. Never log a token or the HTTP response.
        }
    }
    if ('check' === $mode) {
        echo $userId.' '.count($devices).' '.$accepted.PHP_EOL;
    } else {
        echo 'Build push accepted by FCM: '.$accepted.'/'.count($devices).PHP_EOL;
    }
    exit($accepted === count($devices) && ($accepted || 'check' === $mode) ? 0 : 1);
} catch (Throwable $error) {
    fwrite(STDERR, 'Build push unavailable ('.$error::class.').'.PHP_EOL);
    exit(1);
}
