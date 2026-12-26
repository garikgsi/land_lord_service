<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\UserPreferenceInput;
use App\Entity\User;
use App\Service\UserPreferenceService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/me/preferences')]
#[OA\Tag(name: 'Личные настройки')]
final class UserPreferenceController extends AbstractController
{
    #[Route('', methods: ['GET'])]
    #[OA\Get(summary: 'Личные настройки текущего пользователя', description: 'Возвращает только сохранённые значения.')]
    #[OA\Response(response: 200, description: 'Настройки', content: new OA\JsonContent(ref: '#/components/schemas/UserPreferences'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    public function show(#[CurrentUser] User $user, UserPreferenceService $preferences): JsonResponse
    {
        return new JsonResponse(['values' => (object) $preferences->read($user)], headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/{key}', methods: ['PUT'])]
    #[OA\Put(summary: 'Сохранить одну настройку текущего пользователя')]
    #[OA\Parameter(name: 'key', description: 'theme, dashboard.debt-report, dashboard.accrual-report, dashboard.object-tax-accruals, dashboard.contracts, dashboard.meter-verifications, object-tax.<id>.expanded или table.<имя таблицы>.<параметр>. Доступные параметры таблиц: hidden-columns, sort, show-deleted, page-size.', in: 'path', required: true, schema: new OA\Schema(type: 'string', maxLength: 64), example: 'table.dashboard-debts.sort')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/UserPreferenceInput'))]
    #[OA\Response(response: 204, description: 'Настройка сохранена')]
    #[OA\Response(ref: '#/components/responses/BadRequest', response: 400)]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/NotFound', response: 404)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    #[OA\Response(ref: '#/components/responses/UnsupportedMediaType', response: 415)]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    public function update(
        string $key,
        #[CurrentUser]
        User $user,
        #[MapRequestPayload(acceptFormat: 'json')]
        UserPreferenceInput $input,
        UserPreferenceService $preferences,
    ): Response {
        $preferences->save($user, $key, $input->value);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
