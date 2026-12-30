<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\AccrualRegistryQuery;
use App\Dto\AccrualReportQuery;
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
    #[OA\Get(description: 'Начисления всех договоров и денежные итоги по всей отфильтрованной выборке. Сортировка по умолчанию идёт по убыванию месяца и разницы между действующим начислением и суммой активных оплат.', summary: 'Реестр начислений')]
    #[OA\Parameter(name: 'activeOnly', description: 'Действующие договоры на текущую дату в Москве', in: 'query', schema: new OA\Schema(type: 'boolean', default: true))]
    #[OA\Parameter(name: 'unpaidOnly', description: 'Начисления с положительным остатком, неоплаченная и частично оплаченная коммуналка', in: 'query', schema: new OA\Schema(type: 'boolean', default: true))]
    #[OA\Parameter(name: 'debtOnly', description: 'Только долги с наступившим сроком, включая неоплаченную или частично оплаченную коммуналку. Применяется при отсутствии unpaidOnly.', in: 'query', deprecated: true, schema: new OA\Schema(type: 'boolean'))]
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

    #[Route('/api/accruals/report', methods: ['GET'])]
    #[OA\Get(description: 'Одна строка на действующий подписанный договор, срок которого пересекается с выбранным месяцем. По умолчанию текущий месяц по Москве. Договоры без начислений включены. Доступно бухгалтеру, директору и суперадминистратору.', summary: 'Отчет по начислениям')]
    #[OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', default: 1, minimum: 1))]
    #[OA\Parameter(name: 'periodMonth', description: 'Первое число выбранного месяца', in: 'query', schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Parameter(name: 'renterId', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1))]
    #[OA\Parameter(name: 'objectId', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1))]
    #[OA\Parameter(name: 'accrualType', description: 'Аренда или коммуналка. Для коммуналки выбираются договоры, по которым она предусмотрена или уже учитывалась в этом месяце.', in: 'query', schema: new OA\Schema(type: 'string', enum: ['rent', 'utility']))]
    #[OA\Parameter(name: 'noAccruals', description: 'Только договоры без действующего начисления выбранного типа. Когда тип не задан, должны отсутствовать оба начисления.', in: 'query', schema: new OA\Schema(type: 'boolean', default: false))]
    #[OA\Parameter(name: 'discountOnly', description: 'Только строки, где итоговое начисление аренды меньше суммы «По договору». Строки без начисления исключаются.', in: 'query', schema: new OA\Schema(type: 'boolean', default: false))]
    #[OA\Parameter(name: 'sort', description: 'Столбцы contractNum, renterName, objectName, contractAmount, rent или utility. Префикс «-» задаёт убывание.', in: 'query', schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'Отчет по начислениям', content: new OA\JsonContent(ref: '#/components/schemas/ContractAccrualReport'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    public function report(
        #[CurrentUser]
        User $actor,
        ContractAccrualService $accruals,
        #[MapQueryString(validationFailedStatusCode: 422)]
        AccrualReportQuery $input
    ): JsonResponse
    {
        return $this->json($accruals->accrualReport($input, $actor));
    }

    #[Route('/api/accruals/debt-summary', methods: ['GET'])]
    #[OA\Get(summary: 'Карточки отчета по долгам')]
    #[OA\Response(response: 200, description: 'Денежные долги по объектам, доли оплаты и поступления по дням со сравнением с предыдущим месяцем. До начисления обеспечение подписанного договора входит в depositDue и remaining по сумме договора, без увеличения charged. utilityDebt считает коммунальные начисления со статусом unpaid или partial с даты оплаты включительно по Москве. utilityUnpaid, utilityPartial и utilityPaid учитывают фактические статусы независимо от срока.')]
    public function debtSummary(
        #[CurrentUser]
        User $actor,
        ContractAccrualService $accruals,
        #[MapQueryString(validationFailedStatusCode: 422)]
        AccrualRegistryQuery $input = new AccrualRegistryQuery(),
    ): JsonResponse {
        return $this->json($accruals->debtReportSummary($input, $actor), headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/api/accruals/report/summary', methods: ['GET'])]
    #[OA\Get(summary: 'Карточки отчета по начислениям')]
    #[OA\Parameter(name: 'discountOnly', description: 'Только строки, где итоговое начисление аренды меньше суммы «По договору». Строки без начисления исключаются.', in: 'query', schema: new OA\Schema(type: 'boolean', default: false))]
    #[OA\Response(response: 200, description: 'Суммы и количество начислений, сравнение аренды по месяцам и суммы по арендаторам. depositMissing показывает число договоров с положительным обеспечением без действующего начисления.')]
    public function reportSummary(
        #[CurrentUser]
        User $actor,
        ContractAccrualService $accruals,
        #[MapQueryString(validationFailedStatusCode: 422)]
        AccrualReportQuery $input = new AccrualReportQuery(),
    ): JsonResponse {
        return $this->json($accruals->accrualReportSummary($input, $actor), headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/api/accruals/export', methods: ['GET'])]
    #[OA\Get(description: 'Один лист по фильтрам и сортировке реестра без ограничения по page. Каждый платеж занимает отдельную строку с погашенной суммой и датой Excel. При переплате полная сумма платежа указана в комментарии. Списания из кошелька отмечены отдельно. Период хранится как дата начала месяца, квартала или года. Начисление без платежей занимает одну строку. Начисленная сумма и остаток указываются один раз. Скидки, каникулы и статус полной оплаты выводятся в столбце «Комментарий».', summary: 'Скачать начисления в Excel')]
    #[OA\Parameter(name: 'allPeriods', description: 'Убрать ограничение по месяцу, остальные фильтры применяются', in: 'query', schema: new OA\Schema(type: 'boolean', default: false))]
    #[OA\Parameter(name: 'accrualType', description: 'Выгрузить начисления выбранного типа', in: 'query', schema: new OA\Schema(ref: '#/components/schemas/ContractAccrualType'))]
    #[OA\Parameter(name: 'columns', description: 'Столбцы реестра через запятую. Сумма платежа, дата оплаты и комментарий включаются всегда.', in: 'query', schema: new OA\Schema(type: 'string'))]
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

        return $excel->download('accruals.xlsx', $rows->accrualSheet($items, $input->columns, paymentDetails: true));
    }

    #[Route('/api/accruals/debts/export', methods: ['GET'])]
    #[OA\Get(description: 'Одна строка на начисление с начисленной суммой, совокупной оплатой, просроченным остатком и сроком оплаты. Денежные суммы записываются числами, сроки оплаты и начало периода — датами Excel. Применяются фильтры, сортировка и выбранные столбцы отчета по долгам. Параметр page не ограничивает выгрузку.', summary: 'Скачать отчет по долгам в Excel')]
    #[OA\Parameter(name: 'allPeriods', description: 'Убрать ограничение по месяцу, остальные фильтры применяются', in: 'query', schema: new OA\Schema(type: 'boolean', default: false))]
    #[OA\Parameter(name: 'accrualType', description: 'Выгрузить начисления выбранного типа', in: 'query', schema: new OA\Schema(ref: '#/components/schemas/ContractAccrualType'))]
    #[OA\Parameter(name: 'columns', description: 'Столбцы отчета через запятую. Для «Тип начисления» используйте accrualType, для «Период» — periodMonth, для «Долг» — remainingAmount.', in: 'query', schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'Файл Excel', content: new OA\MediaType(mediaType: ExcelWorkbook::MEDIA_TYPE, schema: new OA\Schema(type: 'string', format: 'binary')))]
    public function debtExport(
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

        return $excel->download('debts.xlsx', $rows->accrualSheet($items, $input->columns, paymentDetails: false));
    }
}
