<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\MeterInput;
use App\Dto\MeterListQuery;
use App\Dto\MeterVerificationDeadlineQuery;
use App\Entity\Meter;
use App\Service\MeterService;
use App\Service\RegistryRestoration;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/meters')]
#[OA\Tag(name: 'Приборы учёта')]
final class MeterController extends AbstractController
{
    #[Route('', methods: ['GET'])]
    #[OA\Get(description: 'Фильтры objectId (включая счетчики помещений), spaceId и utilityId объединяются с поиском query и состоянием установки state. Результат разбит на страницы по 20 записей.', summary: 'Meter: список')]
    #[OA\Response(response: 200, description: 'Список записей', content: new OA\JsonContent(ref: '#/components/schemas/MeterList'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    public function list(
        #[MapQueryString]
        MeterListQuery $input,
        MeterService $records
    ): JsonResponse
    {
        if ($input->showDeleted) {
            $this->denyAccessUnlessGranted('ROLE_ADMIN');
        }

        return $this->json($records->list($input));
    }

    #[Route('/verification-deadlines/summary', methods: ['GET'])]
    #[IsGranted('METER_VERIFICATION_DASHBOARD_VIEW')]
    #[OA\Get(description: 'Количество приборов по коммуникациям, просроченные поверки, ближайшая поверка с объектом и коммуникацией, календарь на текущий и пять следующих месяцев. При указанном objectId сводка ограничена объектом и его помещениями.', summary: 'Сводка поверок счётчиков для дашборда')]
    #[OA\Parameter(name: 'objectId', description: 'Объект', in: 'query', schema: new OA\Schema(type: 'integer', maximum: 2147483647, minimum: 1))]
    #[OA\Response(response: 200, description: 'Сводка поверок', content: new OA\JsonContent(ref: '#/components/schemas/MeterVerificationDeadlineSummary'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    public function verificationDeadlineSummary(
        MeterService $records,
        #[MapQueryParameter(options: ['min_range' => 1, 'max_range' => 2147483647], validationFailedStatusCode: 422)]
        ?int $objectId = null
    ): JsonResponse
    {
        return $this->json($records->verificationDeadlineSummary($objectId));
    }

    #[Route('/verification-deadlines', methods: ['GET'])]
    #[IsGranted('METER_VERIFICATION_DASHBOARD_VIEW')]
    #[OA\Get(description: 'Список установленных приборов для администратора и технаря. По умолчанию отсортирован по дате следующей поверки. overdueOnly оставляет даты раньше сегодняшней.', summary: 'Сроки поверки счётчиков для дашборда')]
    #[OA\Response(response: 200, description: 'Сроки поверки', content: new OA\JsonContent(ref: '#/components/schemas/MeterVerificationDeadlineList'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    public function verificationDeadlines(
        #[MapQueryString(validationFailedStatusCode: 422)]
        MeterVerificationDeadlineQuery $input,
        MeterService $records
    ): JsonResponse
    {
        return $this->json($records->verificationDeadlines($input));
    }

    #[Route('/{id}', requirements: ['id' => '\\d+'], methods: ['GET'])]
    #[OA\Get(summary: 'Meter: карточка')]
    #[OA\Response(response: 200, description: 'Запись', content: new OA\JsonContent(ref: '#/components/schemas/Meter'))]
    public function show(
        #[MapEntity(id: 'id')]
        Meter $record,
        MeterService $records
    ): JsonResponse
    {
        return $this->json($records->present($record));
    }

    #[Route('', methods: ['POST'])]
    #[IsGranted('METER_INSTALL')]
    #[OA\Post(description: 'Администратор и технарь могут создать прибор без места установки либо сразу установить его. objectId и spaceId необязательны, одновременно заполняется не больше одного. Собственный readingDay задаёт только администратор; технарь наследует график объекта. objectUnityProviderId — необязательная связь поставщика объекта при установке общего счётчика. Не ID глобального справочника. Для Space отсутствует. Необязательные model и comment относятся к самому прибору и сохраняются после снятия; пустые строки нормализуются в null.', summary: 'Meter: создать')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: MeterInput::class)))]
    #[OA\Response(response: 201, description: 'Создано', content: new OA\JsonContent(ref: '#/components/schemas/Meter'))]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    public function create(
        #[MapRequestPayload(acceptFormat: 'json')]
        MeterInput $input,
        MeterService $records
    ): JsonResponse
    {
        if (null !== $input->readingDay) {
            $this->denyAccessUnlessGranted('METER_EDIT');
        }

        return $this->json($records->present($records->save($input)), 201);
    }

    #[Route('/{id}', requirements: ['id' => '\\d+'], methods: ['PUT'])]
    #[IsGranted('METER_EDIT')]
    #[OA\Put(description: 'Только администратор.', summary: 'Meter: изменить')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: MeterInput::class)))]
    #[OA\Response(response: 200, description: 'Сохранено', content: new OA\JsonContent(ref: '#/components/schemas/Meter'))]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    public function update(
        #[MapEntity(id: 'id')]
        Meter $record,
        #[MapRequestPayload(acceptFormat: 'json')]
        MeterInput $input,
        MeterService $records
    ): JsonResponse
    {
        return $this->json($records->present($records->save($input, $record)));
    }

    #[Route('/{id}', requirements: ['id' => '\\d+'], methods: ['DELETE'])]
    #[IsGranted('METER_EDIT')]
    #[OA\Delete(description: 'Ставит пометку удаления без физического удаления строки. Запись исчезает из рабочих списков; связи и история сохраняются.', summary: 'Пометить запись удалённой')]
    #[OA\Response(response: 204, description: 'Поставлена пометка удаления')]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    public function remove(
        #[MapEntity(id: 'id')]
        Meter $record,
        MeterService $records
    ): \Symfony\Component\HttpFoundation\Response
    {
        $records->remove($record);

        return new \Symfony\Component\HttpFoundation\Response(status: 204);
    }

    #[Route('/{id}/restore', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    #[OA\Post(summary: 'Восстановить удалённую запись')]
    #[OA\Response(response: 204, description: 'Запись активна')]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(response: 409, description: 'Восстановлению препятствуют связанные записи')]
    public function restore(
        int $id,
        RegistryRestoration $restoration
    ): Response
    {
        $restoration->restore(Meter::class, $id);

        return new Response(null, 204);
    }
}
