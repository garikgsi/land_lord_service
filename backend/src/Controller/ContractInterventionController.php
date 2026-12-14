<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\ContractInterventionListQuery;
use App\Dto\ExcelSheet;
use App\Service\ContractInterventionService;
use App\Service\ContractReportRows;
use App\Service\ExcelWorkbook;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Договоры')]
final class ContractInterventionController extends AbstractController
{
    #[Route('/api/contracts/interventions', methods: ['GET'])]
    #[OA\Get(description: 'Неисполненные события только подписанных договоров аренды (индексация и окончание без действительного последующего договора) и сроки продления коммунальных договоров. action: all/indexation/expiry, contractType: all/rental/utility. objectId ограничивает события выбранным объектом. Фильтры и query по номеру, объекту, помещению, арендатору или поставщику объединяются до count/пагинации. Даты по возрастанию: просроченные, затем ближайшие предстоящие; при одинаковой дате ID по убыванию. Одно событие на строку, по 20 строк на страницу. Правила арендной индексации и сортировки во вкладке объекта сохранены.', summary: 'Договоры')]
    #[OA\Parameter(name: 'upcomingOnly', description: 'Даты вмешательства от сегодня до +45 дней включительно по Москве', in: 'query', schema: new OA\Schema(type: 'boolean', default: false))]
    #[OA\Response(response: 200, description: 'События договоров', content: new OA\JsonContent(ref: '#/components/schemas/ContractInterventionList'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    public function list(
        #[MapQueryString(validationFailedStatusCode: 422)]
        ContractInterventionListQuery $input,
        ContractInterventionService $interventions
    ): JsonResponse
    {
        return $this->json($interventions->list($input));
    }

    #[Route('/api/contracts/interventions/summary', methods: ['GET'])]
    #[OA\Get(summary: 'Карточки договоров')]
    #[OA\Response(response: 200, description: 'Ближайшие и просроченные события, распределение по неделям')]
    public function summary(
        ContractInterventionService $interventions,
        #[MapQueryString(validationFailedStatusCode: 422)]
        ContractInterventionListQuery $input = new ContractInterventionListQuery(),
    ): JsonResponse {
        return $this->json($interventions->summary($input), headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/api/contracts/interventions/export', methods: ['GET'])]
    #[OA\Get(description: 'Те же фильтры и порядок, что у реестра договорных событий. Параметр page не ограничивает выгрузку. Даты вмешательства доступны для сортировки как даты Excel.', summary: 'Скачать договоры в Excel')]
    #[OA\Response(response: 200, description: 'Файл Excel', content: new OA\MediaType(mediaType: ExcelWorkbook::MEDIA_TYPE, schema: new OA\Schema(type: 'string', format: 'binary')))]
    public function export(
        ContractInterventionService $interventions,
        ContractReportRows $rows,
        ExcelWorkbook $excel,
        #[MapQueryString(validationFailedStatusCode: 422)]
        ContractInterventionListQuery $input = new ContractInterventionListQuery()
    ): BinaryFileResponse
    {
        $items = $interventions->list($input, paginate: false)['items'];

        [$headers, $selectedRows] = $rows->select(ContractReportRows::INTERVENTION_HEADERS, $rows->interventions($items), $input->columns);

        return $excel->download('contracts.xlsx', new ExcelSheet(
            'Договоры',
            $headers,
            $selectedRows,
            dateFormats: [ContractReportRows::INTERVENTION_HEADERS['interventionDate'] => ExcelWorkbook::DATE_FORMAT],
        ));
    }
}
