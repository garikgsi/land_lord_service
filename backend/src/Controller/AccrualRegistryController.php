<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\AccrualRegistryQuery;
use App\Entity\User;
use App\Service\ContractAccrualService;
use App\Service\ContractReportRows;
use App\Service\ExcelWorkbook;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[OA\Tag(name: 'Договоры аренды: начисления')]
final class AccrualRegistryController extends AbstractController
{
    #[Route('/api/accruals', methods: ['GET'])]
    #[OA\Get(description: 'Начисления всех договоров. Сортировка по умолчанию идёт по убыванию месяца и разницы между действующим начислением и суммой активных оплат.', summary: 'Реестр начислений')]
    #[OA\Parameter(name: 'activeOnly', description: 'Действующие договоры на текущую дату в Москве', in: 'query', schema: new OA\Schema(type: 'boolean', default: true))]
    #[OA\Parameter(name: 'unpaidOnly', description: 'Начисления с положительным остатком, неоплаченная и частично оплаченная коммуналка', in: 'query', schema: new OA\Schema(type: 'boolean', default: true))]
    #[OA\Parameter(name: 'debtOnly', description: 'Положительный остаток с 5-го числа месяца начисления. Применяется при отсутствии unpaidOnly.', in: 'query', deprecated: true, schema: new OA\Schema(type: 'boolean'))]
    #[OA\Parameter(name: 'periodMonth', description: 'Первое число месяца начисления, по умолчанию текущий месяц в Москве', in: 'query', schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Parameter(name: 'allPeriods', description: 'Убрать ограничение по месяцу, остальные фильтры применяются', in: 'query', schema: new OA\Schema(type: 'boolean', default: false))]
    #[OA\Parameter(name: 'accrualType', description: 'Показать начисления выбранного типа', in: 'query', schema: new OA\Schema(ref: '#/components/schemas/ContractAccrualType'))]
    #[OA\Parameter(name: 'sort', description: 'Для сортировки по типу используйте accrualType, по долгу — remainingAmount. Префикс «-» задаёт убывание. При сортировке по долгу коммунальные начисления идут после денежных.', in: 'query', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'renterId', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1))]
    #[OA\Parameter(name: 'objectId', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1))]
    #[OA\Response(response: 200, description: 'Начисления', content: new OA\JsonContent(ref: '#/components/schemas/ContractAccrualList'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    public function list(
        #[CurrentUser]
        User $actor,
        ContractAccrualService $accruals,
        #[MapQueryString]
        AccrualRegistryQuery $input = new AccrualRegistryQuery(),
    ): JsonResponse {
        return $this->json($accruals->list(null, $input->page, $actor, $input));
    }

    #[Route('/api/accruals/export', methods: ['GET'])]
    #[OA\Get(description: 'Все начисления по тем же фильтрам и в том же порядке, что в реестре. Параметр page не ограничивает выгрузку.', summary: 'Скачать начисления в Excel')]
    #[OA\Parameter(name: 'allPeriods', description: 'Убрать ограничение по месяцу, остальные фильтры применяются', in: 'query', schema: new OA\Schema(type: 'boolean', default: false))]
    #[OA\Parameter(name: 'accrualType', description: 'Выгрузить начисления выбранного типа', in: 'query', schema: new OA\Schema(ref: '#/components/schemas/ContractAccrualType'))]
    #[OA\Parameter(name: 'columns', description: 'Столбцы через запятую. Для «Тип начисления» используйте accrualType, для «Долг» — remainingAmount.', in: 'query', schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'Файл Excel', content: new OA\MediaType(mediaType: ExcelWorkbook::MEDIA_TYPE, schema: new OA\Schema(type: 'string', format: 'binary')))]
    public function export(
        #[CurrentUser]
        User $actor,
        ContractAccrualService $accruals,
        ContractReportRows $rows,
        ExcelWorkbook $excel,
        #[MapQueryString]
        AccrualRegistryQuery $input = new AccrualRegistryQuery()
    ): BinaryFileResponse
    {
        $items = $accruals->list(null, $input->page, $actor, $input, paginate: false)['items'];

        [$headers, $selectedRows] = $rows->select(ContractReportRows::ACCRUAL_HEADERS, $rows->accruals($items), $input->columns);

        return $excel->download('accruals.xlsx', 'Начисления', $headers, $selectedRows);
    }
}
