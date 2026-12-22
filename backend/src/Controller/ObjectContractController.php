<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\ObjectContractListQuery;
use App\Entity\RentalObject;
use App\Service\ContractService;
use OpenApi\Attributes as OA;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Договоры')]
final class ObjectContractController extends AbstractController
{
    #[Route('/api/objects/{id}/contracts', requirements: ['id' => '\\d+'], methods: ['GET'])]
    #[OA\Get(description: 'По умолчанию возвращает все договоры объекта, включая историю и неподписанные. Фильтры применяются совместно до пагинации по 20 записей. Сортировка по фактической дате окончания с учётом расторжения по убыванию, при равенстве по ID по убыванию. Удалённые записи исключены. Просмотр всем авторизованным ролям.', summary: 'Договоры арендаторов объекта')]
    #[OA\Parameter(name: 'query', description: 'Поиск по части ИНН или наименования арендатора без учёта регистра', in: 'query', schema: new OA\Schema(type: 'string', maxLength: 120))]
    #[OA\Parameter(name: 'status', description: 'Статус договора. signing включает неподписанные договоры, active, upcoming, finished и cancelled применяются к подписанным договорам.', in: 'query', schema: new OA\Schema(type: 'string', default: 'all', enum: ['all', 'signing', 'active', 'upcoming', 'finished', 'cancelled']))]
    #[OA\Parameter(name: 'contractTypeId', description: 'ID типа договора из справочника', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1))]
    #[OA\Parameter(name: 'periodFrom', description: 'Начало периода. Действие договора должно пересекаться с выбранным периодом хотя бы на один день. Учитывается дата аннулирования.', in: 'query', schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Parameter(name: 'periodTo', description: 'Конец периода включительно. Отменённые до начала аренды договоры исключаются при фильтрации по периоду.', in: 'query', schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Response(response: 200, description: 'Договоры арендаторов объекта', content: new OA\JsonContent(ref: '#/components/schemas/ContractList'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(response: 404, description: 'Объект не найден')]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    public function list(
        #[MapEntity(id: 'id')]
        RentalObject $object,
        #[MapQueryString(validationFailedStatusCode: 422)]
        ObjectContractListQuery $input,
        ContractService $contracts
    ): JsonResponse
    {
        return $this->json($contracts->forObject($object, $input));
    }
}
