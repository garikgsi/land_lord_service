<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Repository\AccessTokenRepository;
use App\Service\PushDeviceService;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\AccessToken\HeaderAccessTokenExtractor;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/notifications/device')]
#[OA\Tag(name: 'Уведомления')]
final readonly class PushDeviceController
{
    public function __construct(private AccessTokenRepository $tokens, private PushDeviceService $devices)
    {
    }

    #[Route('', methods: ['PUT', 'DELETE'])]
    #[OA\Put(
        summary: 'Привязать или обновить FCM-токен Android текущего сеанса',
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['token'], properties: [new OA\Property(property: 'token', type: 'string', maxLength: 2048, minLength: 1, writeOnly: true)]
        )),
    )]
    #[OA\Delete(summary: 'Отключить push текущего сеанса')]
    #[OA\Response(response: 204, description: 'Регистрация обновлена или удалена')]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(response: 422, description: 'Некорректный токен')]
    public function update(Request $request, #[CurrentUser] User $user): Response
    {
        $plain = (new HeaderAccessTokenExtractor())->extractAccessToken($request);
        $session = null === $plain ? null : $this->tokens->findUsable($plain);
        if (null === $session || $session->getUser()->getId() !== $user->getId()) {
            return new Response(status: 401);
        }

        if ($request->isMethod('DELETE')) {
            $this->devices->unregister($session->getId());
        } else {
            $token = $request->toArray()['token'] ?? null;
            if (!is_string($token) || !preg_match('/\A[\x21-\x7e]{1,2048}\z/', $token)) {
                return new Response(status: 422);
            }
            $this->devices->register($session->getId(), $token);
        }

        return new Response(status: 204);
    }
}
