<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class BrowserSessionCookie
{
    private const NAME = 'landlordservice_browser_session';
    private const PATH = '/api/auth';

    public function __construct(
        #[Autowire('%kernel.environment%')]
        private string $environment,
    ) {
    }

    public function get(Request $request): ?string
    {
        return $this->accepts($request) ? $request->cookies->get(self::NAME) : null;
    }

    public function set(Request $request, Response $response, #[\SensitiveParameter] string $accessToken): void
    {
        if (!$this->accepts($request)) {
            return;
        }

        $response->headers->setCookie(Cookie::create(
            self::NAME,
            $accessToken,
            path: self::PATH,
            secure: $this->isSecure($request),
            httpOnly: true,
            sameSite: Cookie::SAMESITE_STRICT,
        ));
    }

    public function clear(Request $request, Response $response, #[\SensitiveParameter] string $accessToken): void
    {
        if ($this->get($request) === $accessToken) {
            $response->headers->clearCookie(
                self::NAME,
                self::PATH,
                secure: $this->isSecure($request),
                httpOnly: true,
                sameSite: Cookie::SAMESITE_STRICT,
            );
        }
    }

    private function accepts(Request $request): bool
    {
        return '1' === $request->headers->get('X-Browser-Session')
            && in_array($request->headers->get('Sec-Fetch-Site'), [null, 'same-origin'], true);
    }

    private function isSecure(Request $request): bool
    {
        return 'prod' === $this->environment || $request->isSecure();
    }
}
