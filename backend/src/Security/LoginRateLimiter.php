<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RateLimiter\RequestRateLimiterInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

final readonly class LoginRateLimiter implements RequestRateLimiterInterface
{
    private const RETRY_AT = '_login_retry_at';

    public function __construct(
        #[Autowire(service: 'limiter.login_pair')]
        private RateLimiterFactoryInterface $pairs,
        #[Autowire(service: 'limiter.login_ip')]
        private RateLimiterFactoryInterface $addresses,
        #[Autowire(service: 'app.login_audit')]
        private LoggerInterface $audit,
    ) {
    }

    public function consume(Request $request): RateLimit
    {
        $address = $this->addresses->create($request->getClientIp())->consume(0);
        if (0 === $address->getRemainingTokens()) {
            $limit = new RateLimit(0, $address->getRetryAfter(), false, $address->getLimit());
        } else {
            // Reserve before password verification, including concurrent requests.
            $limit = $this->pair($request)->consume();
        }
        if (!$limit->isAccepted()) {
            $request->attributes->set(self::RETRY_AT, $limit->getRetryAfter()->getTimestamp());
        }

        return $limit;
    }

    public function reset(Request $request): void
    {
        $this->pair($request)->reset();
    }

    /** Returns the remaining wait in seconds, or zero for an ordinary refusal. */
    public function recordFailure(Request $request): int
    {
        // JsonLoginAuthenticator rejects empty credentials before CheckPassportEvent.
        if (!$request->attributes->has(SecurityRequestAttributes::LAST_USERNAME)) {
            $request->attributes->set(SecurityRequestAttributes::LAST_USERNAME, $request->getPayload()->getString('email'));
            $this->consume($request);
        }

        $retryAfter = 0;
        if ($request->attributes->has(self::RETRY_AT)) {
            $retryAfter = max(1, $request->attributes->getInt(self::RETRY_AT) - time());
        } else {
            $this->addresses->create($request->getClientIp())->consume();
        }

        $this->audit->warning(json_encode([
            'time' => gmdate(\DateTimeInterface::ATOM),
            'event' => $retryAfter > 0 ? 'login.throttled' : 'login.failed',
            'ip' => $request->getClientIp(),
            'login' => mb_substr($this->login($request), 0, User::EMAIL_MAX_LENGTH),
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));

        return $retryAfter;
    }

    private function pair(Request $request): LimiterInterface
    {
        return $this->pairs->create(hash('sha256', $request->getClientIp()."\0".$this->login($request)));
    }

    private function login(Request $request): string
    {
        return mb_strtolower(trim($request->attributes->getString(SecurityRequestAttributes::LAST_USERNAME)));
    }
}
