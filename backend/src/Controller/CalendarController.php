<?php

declare(strict_types=1);

namespace App\Controller;

use App\Calendar\CalendarScope;
use App\Dto\ContractCalendarQuery;
use App\Dto\PersonalCalendarEventInput;
use App\Dto\PersonalCalendarEventView;
use App\Entity\User;
use App\Service\CalendarTaskSummaryService;
use App\Service\PersonalCalendarService;
use App\Service\RoleCalendarService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/calendar')]
#[OA\Tag(name: 'Календарь')]
final class CalendarController extends AbstractController
{
    #[Route('/tasks', methods: ['GET'])]
    #[OA\Get(description: 'Считает доступные ролевые и личные задачи со сроком по текущую дату включительно. Границы дня и месяца определяются по Москве.', summary: 'Счётчик невыполненных задач и задачи прошлых месяцев')]
    #[OA\Response(response: 200, description: 'Количество и просроченные задачи в порядке возрастания дедлайна', content: new OA\JsonContent(ref: '#/components/schemas/CalendarTaskSummary'))]
    #[OA\Response(response: 401, description: 'Требуется авторизация')]
    #[OA\Response(response: 503, description: 'Хранилище календаря недоступно')]
    public function tasks(
        #[CurrentUser]
        User $user,
        CalendarTaskSummaryService $tasks
    ): JsonResponse
    {
        return $this->json($tasks->summarize($user));
    }

    #[Route('/scopes', methods: ['GET'])]
    #[OA\Get(summary: 'Доступные календари')]
    #[OA\Response(response: 200, description: 'Ролевые календари и собственный личный календарь', content: new OA\JsonContent(ref: '#/components/schemas/CalendarScopes'))]
    public function scopes(
        #[CurrentUser]
        User $user,
        PersonalCalendarService $personalEvents
    ): JsonResponse
    {
        $scopes = array_filter(CalendarScope::cases(), static fn (CalendarScope $scope): bool => $scope->allows($user));

        return $this->json([
            'items' => array_values(array_map(
                static fn (CalendarScope $scope): array => ['id' => $scope->value, 'label' => $scope->label()],
                $scopes,
            )),
            'canAssign' => $personalEvents->canAssign($user),
        ]);
    }

    #[Route('/employees', methods: ['GET'])]
    #[OA\Get(summary: 'Активные сотрудники для назначения личного события')]
    #[OA\Response(response: 200, description: 'Сотрудники', content: new OA\JsonContent(ref: '#/components/schemas/CalendarEmployees'))]
    #[OA\Response(response: 403, description: 'Доступно директору')]
    public function employees(
        #[CurrentUser]
        User $user,
        PersonalCalendarService $personalEvents
    ): JsonResponse
    {
        return $this->json(['items' => $personalEvents->employees($user)]);
    }

    #[Route('/{scope}/events', requirements: ['scope' => 'all|lawyer|technician|accountant|personal'], methods: ['GET'])]
    #[OA\Get(description: 'Связанная операция может автоматически закрыть одну задачу после успешного сохранения. Календарь бухгалтера включает создание и оплату имущественных начислений и доступен также директору.', summary: 'События выбранного календаря')]
    #[OA\Response(response: 200, description: 'События', content: new OA\JsonContent(ref: '#/components/schemas/ContractCalendar'))]
    #[OA\Response(response: 403, description: 'Ролевой календарь недоступен')]
    public function events(
        CalendarScope $scope,
        #[CurrentUser]
        User $user,
        #[MapQueryString(validationFailedStatusCode: 422)]
        ContractCalendarQuery $range,
        RoleCalendarService $roleEvents,
        PersonalCalendarService $personalEvents
    ): JsonResponse
    {
        if (CalendarScope::Personal === $scope) {
            return $this->json(['items' => $personalEvents->list($user, $range)]);
        }

        $items = $roleEvents->list($scope, $user, $range);
        if (CalendarScope::All === $scope) {
            $items = [...$items, ...array_map(static fn (PersonalCalendarEventView $event): array => $event->jsonSerialize(), $personalEvents->list($user, $range))];
            usort($items, static fn (array $a, array $b): int => [$a['start'], $a['id']] <=> [$b['start'], $b['id']]);
        }

        return $this->json(['items' => $items]);
    }

    #[Route('/{scope}/events/{id}/complete', requirements: ['scope' => 'lawyer|technician|accountant', 'id' => '\d+'], methods: ['PUT'])]
    #[OA\Put(description: 'Единая отметка для календаря. При повторном запросе автор и время первой отметки сохраняются.', summary: 'Отметить ролевое событие выполненным')]
    #[OA\Response(response: 200, description: 'Событие и запись о выполнении', content: new OA\JsonContent(ref: '#/components/schemas/ContractCalendarEvent'))]
    #[OA\Response(response: 403, description: 'Ролевой календарь недоступен')]
    #[OA\Response(response: 404, description: 'Событие не найдено в этом календаре')]
    public function complete(
        CalendarScope $scope,
        int $id,
        #[CurrentUser]
        User $user,
        RoleCalendarService $events
    ): JsonResponse
    {
        return $this->json($events->complete($scope, $id, $user));
    }

    #[Route('/personal/events/{id}/complete', requirements: ['id' => '\d+'], methods: ['PUT'])]
    #[OA\Put(description: 'Владелец может отметить собственное событие. Поручение может отметить ответственный или автор. Повтор сохраняет первую отметку.', summary: 'Отметить личное событие выполненным')]
    #[OA\Response(response: 200, description: 'Личное событие и запись о выполнении', content: new OA\JsonContent(ref: '#/components/schemas/ContractCalendarEvent'))]
    #[OA\Response(response: 404, description: 'Личное событие недоступно')]
    public function completePersonal(
        int $id,
        #[CurrentUser]
        User $user,
        PersonalCalendarService $events
    ): JsonResponse
    {
        return $this->json($events->complete($user, $id));
    }

    #[Route('/personal/events', methods: ['POST'])]
    #[OA\Post(summary: 'Добавить личное событие себе или назначенному сотруднику')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/PersonalCalendarEventInput'))]
    #[OA\Response(response: 201, description: 'Созданное событие', content: new OA\JsonContent(ref: '#/components/schemas/ContractCalendarEvent'))]
    public function createPersonal(
        #[CurrentUser]
        User $user,
        #[MapRequestPayload]
        PersonalCalendarEventInput $input,
        PersonalCalendarService $events
    ): JsonResponse
    {
        return $this->json($events->create($user, $input), 201);
    }

    #[Route('/personal/events/{id}', requirements: ['id' => '\d+'], methods: ['PUT'])]
    #[OA\Put(summary: 'Изменить событие собственного календаря')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/PersonalCalendarEventInput'))]
    #[OA\Response(response: 200, description: 'Событие', content: new OA\JsonContent(ref: '#/components/schemas/ContractCalendarEvent'))]
    #[OA\Response(response: 404, description: 'Событие не найдено в собственном календаре')]
    public function updatePersonal(
        int $id,
        #[CurrentUser]
        User $user,
        #[MapRequestPayload]
        PersonalCalendarEventInput $input,
        PersonalCalendarService $events
    ): JsonResponse
    {
        return $this->json($events->update($user, $id, $input));
    }
}
