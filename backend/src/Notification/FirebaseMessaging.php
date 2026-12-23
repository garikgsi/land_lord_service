<?php

declare(strict_types=1);

namespace App\Notification;

use Google\Auth\Credentials\ServiceAccountCredentials;
use Google\Auth\HttpHandler\Guzzle7HttpHandler;
use GuzzleHttp\Client;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class FirebaseMessaging
{
    private string $bearer = '';
    private int $expires = 0;
    private string $endpoint = '';

    public function __construct(
        #[Autowire('%env(FCM_CREDENTIALS)%')]
        private readonly string $credentials,
        private readonly Client $client = new Client(['connect_timeout' => 3, 'timeout' => 10, 'allow_redirects' => false]),
    ) {
    }

    public function configured(): bool
    {
        return is_file($this->credentials) && is_readable($this->credentials);
    }

    /** False means the registration is no longer valid. */
    public function send(#[\SensitiveParameter] string $token, \App\Entity\Notification $notification): bool
    {
        $notificationId = $notification->getId();

        return $this->post([
            'token' => $token,
            'notification' => ['title' => 'Land Lord Service', 'body' => 'Откройте напоминание по договору.'],
            'data' => array_filter([
                'notificationId' => (string) $notificationId,
                'sourcePath' => $notification->getSourcePath(),
                'taskPath' => $notification->getTaskPath(),
            ]),
            'android' => ['notification' => ['tag' => 'lls-'.$notificationId]],
        ]);
    }

    public function sendBuildResult(#[\SensitiveParameter] string $token, string $revision, string $body, bool $validateOnly): bool
    {
        return $this->post([
            'token' => $token,
            'notification' => ['title' => 'Сборка LLS', 'body' => $body],
            'android' => ['notification' => ['tag' => 'lls-build-'.$revision]],
        ], $validateOnly);
    }

    private function post(#[\SensitiveParameter] array $message, bool $validateOnly = false): bool
    {
        if (time() >= $this->expires) {
            $key = json_decode(file_get_contents($this->credentials), true, flags: JSON_THROW_ON_ERROR);
            $account = new ServiceAccountCredentials('https://www.googleapis.com/auth/firebase.messaging', $key);
            $auth = $account->fetchAuthToken(new Guzzle7HttpHandler($this->client));
            $this->endpoint = 'https://fcm.googleapis.com/v1/projects/'.rawurlencode($key['project_id']).'/messages:send';
            $this->bearer = $auth['access_token'];
            $this->expires = time() + $auth['expires_in'] - 60;
        }

        $payload = ['message' => $message];
        if ($validateOnly) {
            $payload['validate_only'] = true;
        }
        $response = $this->client->post($this->endpoint, [
            'headers' => ['Authorization' => 'Bearer '.$this->bearer],
            'http_errors' => false,
            'json' => $payload,
        ]);
        $body = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        if (200 === $response->getStatusCode() && ($validateOnly || !empty($body['name']))) {
            return true;
        }
        if (401 === $response->getStatusCode()) {
            $this->expires = 0;
        }
        foreach ($body['error']['details'] ?? [] as $detail) {
            if ('UNREGISTERED' === ($detail['errorCode'] ?? null)) {
                return false;
            }
        }

        throw new \RuntimeException('FCM request failed.');
    }
}
