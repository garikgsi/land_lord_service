<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;
use Symfony\Component\Security\Http\Authorization\AccessDeniedHandlerInterface;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

final readonly class JsonAuthenticationHandler implements AuthenticationEntryPointInterface, AuthenticationFailureHandlerInterface, AccessDeniedHandlerInterface
{
    public function __construct(private LoginRateLimiter $logins)
    {
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return new JsonResponse(['message' => 'Требуется вход в систему.'], Response::HTTP_UNAUTHORIZED, ['WWW-Authenticate' => 'Bearer']);
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        if ('api_auth_login' === $request->attributes->get('_route')) {
            $wait = $this->logins->recordFailure($request);
            if ($wait > 0) {
                // Symfony rounds the end of the window up to a whole second.
                $minutes = max(1, (int) ceil(($wait - 1) / 60));

                return new JsonResponse(
                    ['message' => sprintf('Слишком много попыток входа. Повторите через %d мин.', $minutes)],
                    Response::HTTP_TOO_MANY_REQUESTS,
                    ['Retry-After' => (string) $wait, 'Cache-Control' => 'no-store']
                );
            }
        }

        return new JsonResponse(['message' => 'Неверная почта или пароль, либо сеанс недействителен.'], Response::HTTP_UNAUTHORIZED, ['WWW-Authenticate' => 'Bearer']);
    }

    public function handle(Request $request, AccessDeniedException $accessDeniedException): Response
    {
        return new JsonResponse(['message' => 'Недостаточно прав доступа.'], Response::HTTP_FORBIDDEN);
    }
}
