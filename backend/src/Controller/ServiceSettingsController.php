<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\ServiceSettingsInput;
use App\Service\ServiceSettingsService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/settings')]
#[OA\Tag(name: 'Настройки')]
final class ServiceSettingsController extends AbstractController
{
    #[Route('', methods: ['GET'])]
    #[OA\Get(summary: 'Общие настройки сервиса')]
    #[OA\Response(response: 200, description: 'Настройки', content: new OA\JsonContent(ref: '#/components/schemas/ServiceSettings'))]
    public function show(
        ServiceSettingsService $settings
    ): JsonResponse
    {
        return $this->json(['meterReadingsEnabled' => $settings->meterReadingsEnabled()]);
    }

    #[Route('', methods: ['PUT'])]
    #[IsGranted('ROLE_ADMIN')]
    #[OA\Put(summary: 'Изменить общие настройки для всех пользователей')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ServiceSettings'))]
    #[OA\Response(response: 200, description: 'Настройки сохранены', content: new OA\JsonContent(ref: '#/components/schemas/ServiceSettings'))]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    public function update(
        #[MapRequestPayload(acceptFormat: 'json')]
        ServiceSettingsInput $input,
        ServiceSettingsService $settings
    ): JsonResponse
    {
        $settings->update($input->meterReadingsEnabled);

        return $this->json(['meterReadingsEnabled' => $input->meterReadingsEnabled]);
    }
}
