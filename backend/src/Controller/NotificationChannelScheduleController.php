<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\NotificationChannelScheduleInput;
use App\Dto\PersonalNotificationSchedulesInput;
use App\Entity\User;
use App\Notification\NotificationChannel;
use App\Service\NotificationChannelScheduleService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;

#[OA\Tag(name: 'Расписание уведомлений')]
final class NotificationChannelScheduleController extends AbstractController
{
    #[Route('/api/settings/notification-channels', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    #[OA\Get(summary: 'Общие расписания внешних каналов уведомлений')]
    #[OA\Response(response: 200, description: 'Расписания', content: new OA\JsonContent(ref: '#/components/schemas/NotificationChannelScheduleList'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    public function common(NotificationChannelScheduleService $schedules): JsonResponse
    {
        return $this->json(['channels' => $schedules->list()], headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/api/settings/notification-channels/{channel}', methods: ['PUT'])]
    #[IsGranted('ROLE_ADMIN')]
    #[OA\Put(summary: 'Сохранить общее окно отправки канала', description: 'Передайте расписание с enabled=true.')]
    #[OA\Parameter(name: 'channel', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'push')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/NotificationChannelScheduleInput'))]
    #[OA\Response(response: 204, description: 'Расписание сохранено')]
    #[OA\Response(ref: '#/components/responses/BadRequest', response: 400)]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(ref: '#/components/responses/NotFound', response: 404)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    #[OA\Response(ref: '#/components/responses/UnsupportedMediaType', response: 415)]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    public function saveCommon(
        NotificationChannel $channel,
        #[MapRequestPayload(acceptFormat: 'json', serializationContext: [AbstractNormalizer::REQUIRE_ALL_PROPERTIES => true])]
        NotificationChannelScheduleInput $input,
        NotificationChannelScheduleService $schedules,
    ): Response {
        $schedules->saveCommon($channel, $input->schedule);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route('/api/me/notification-channels', methods: ['GET'])]
    #[OA\Get(summary: 'Личные и общие расписания каналов текущего пользователя')]
    #[OA\Response(response: 200, description: 'Расписания', content: new OA\JsonContent(ref: '#/components/schemas/NotificationChannelScheduleList'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    public function personal(#[CurrentUser] User $user, NotificationChannelScheduleService $schedules): JsonResponse
    {
        return $this->json(['channels' => $schedules->list($user)], headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/api/me/notification-channels', methods: ['PATCH'])]
    #[OA\Patch(summary: 'Сохранить изменения личных расписаний одним запросом', description: 'Передайте изменённые каналы. Значение schedule=null возвращает канал к общим настройкам. Изменения сохраняются вместе.')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/PersonalNotificationSchedulesInput'))]
    #[OA\Response(response: 204, description: 'Расписания сохранены')]
    #[OA\Response(ref: '#/components/responses/BadRequest', response: 400)]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/NotFound', response: 404)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    #[OA\Response(ref: '#/components/responses/UnsupportedMediaType', response: 415)]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    public function savePersonalChanges(
        #[CurrentUser]
        User $user,
        #[MapRequestPayload(acceptFormat: 'json', serializationContext: [AbstractNormalizer::REQUIRE_ALL_PROPERTIES => true])]
        PersonalNotificationSchedulesInput $input,
        NotificationChannelScheduleService $schedules,
    ): Response {
        $schedules->savePersonalChanges($user, $input->channels);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route('/api/me/notification-channels/{channel}', methods: ['PUT'])]
    #[OA\Put(summary: 'Сохранить личные параметры канала', description: 'Значение schedule=null возвращает канал к общим настройкам.')]
    #[OA\Parameter(name: 'channel', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'push')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/NotificationChannelScheduleInput'))]
    #[OA\Response(response: 204, description: 'Расписание сохранено')]
    #[OA\Response(ref: '#/components/responses/BadRequest', response: 400)]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/NotFound', response: 404)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    #[OA\Response(ref: '#/components/responses/UnsupportedMediaType', response: 415)]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    public function savePersonal(
        NotificationChannel $channel,
        #[CurrentUser]
        User $user,
        #[MapRequestPayload(acceptFormat: 'json', serializationContext: [AbstractNormalizer::REQUIRE_ALL_PROPERTIES => true])]
        NotificationChannelScheduleInput $input,
        NotificationChannelScheduleService $schedules,
    ): Response {
        $schedules->savePersonal($user, $channel, $input->schedule);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
