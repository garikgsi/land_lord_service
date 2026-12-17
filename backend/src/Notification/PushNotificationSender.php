<?php

declare(strict_types=1);

namespace App\Notification;

use App\Entity\NotificationDelivery;
use App\Service\PushDeviceService;

final readonly class PushNotificationSender implements NotificationSenderInterface
{
    public function __construct(private PushDeviceService $devices, private FirebaseMessaging $firebase)
    {
    }

    public function channel(): NotificationChannel
    {
        return NotificationChannel::Push;
    }

    public function send(NotificationDelivery $delivery): void
    {
        if (!$this->firebase->configured()) {
            throw new ChannelUnavailable('Не настроен Firebase.');
        }

        $id = $delivery->getId();
        $userId = $delivery->getNotification()->getUser()->getId();
        $failed = false;
        foreach ($this->devices->pending($userId, $id) as $deviceId => $token) {
            try {
                if ($this->firebase->send($token, $delivery->getNotification())) {
                    $this->devices->accepted($id, $deviceId);
                } else {
                    $this->devices->invalidate($deviceId, $token);
                }
            } catch (\Throwable) {
                $failed = true;
            }
        }

        $accepted = $this->devices->hasReceipt($id);
        if ($failed && (!$accepted || $delivery->getAttemptCount() < \App\Service\NotificationDeliveryService::MAX_ATTEMPTS)) {
            throw new \RuntimeException('FCM delivery incomplete.');
        }
        if (!$accepted) {
            throw new ChannelUnavailable('Нет зарегистрированных устройств.');
        }
    }
}
