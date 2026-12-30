<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\ContractAccrualCorrectionInput;
use App\Dto\ContractAccrualCreateInput;
use App\Dto\ContractAccrualListQuery;
use App\Dto\ContractPaymentCancellationInput;
use App\Dto\ContractPaymentInput;
use App\Entity\Contract;
use App\Entity\User;
use App\Entity\UtilityAccrualStatus;
use App\Service\ContractAccrualService;
use OpenApi\Attributes as OA;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/contracts/{id}/accruals', requirements: ['id' => '\\d+'])]
#[OA\Tag(name: 'Договоры аренды: начисления')]
final class ContractAccrualController extends AbstractController
{
    #[Route('', methods: ['GET'])]
    #[OA\Get(
        description: 'По умолчанию показаны начисления за все месяцы от новых к старым. Фильтры применяются до пагинации. Ответ содержит непогашенный остаток и активные платежи. Для черновика доступны начисления по договорным каникулам. Итог начисления учитывает последнюю корректировку. Доступные операции возвращаются для текущего пользователя.',
        summary: 'Начисления по договору аренды',
    )]
    #[OA\Parameter(name: 'accrualId', description: 'Показать одно начисление указанного договора', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1))]
    #[OA\Parameter(name: 'periodMonth', description: 'Первое число выбранного месяца начисления. Без параметра доступны все периоды.', in: 'query', schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Parameter(name: 'accrualType', description: 'Показать начисления выбранного типа', in: 'query', schema: new OA\Schema(ref: '#/components/schemas/ContractAccrualType'))]
    #[OA\Parameter(name: 'sort', description: 'Столбец сортировки с необязательным префиксом «-» для убывания. Для сортировки по типу используйте accrualType, по долгу — remainingAmount. Коммунальные начисления при сортировке по долгу идут после денежных.', in: 'query', schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'Начисления', content: new OA\JsonContent(ref: '#/components/schemas/ContractAccrualList'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(response: 404, description: 'Договор не найден')]
    public function list(
        #[MapEntity(id: 'id')]
        Contract $contract,
        #[MapQueryString]
        ContractAccrualListQuery $input,
        #[CurrentUser]
        User $actor,
        ContractAccrualService $accruals
    ): JsonResponse
    {
        return $this->json($accruals->list($contract, $input->page, $actor, $input));
    }

    #[Route('', methods: ['POST'])]
    #[OA\Post(
        description: 'Бухгалтер, директор или администратор создаёт только недостающие начисления за выбранный расчётный период подписанного договора. GET возвращает периоды по видам в accrualPeriodsByType. При type=rent или utility добавляется только выбранный вид. Для both нужны обе недостающие строки за период. Без type добавляются все недостающие строки. Если в месяце есть действующее начисление коммуналки, начисляется полный месячный платёж аренды. В остальных случаях новая аренда рассчитывается по дням действия договора. При создании аренды доступные средства кошелька договора сразу оплачивают её полностью или частично. До обновления схемы при наличии переплаты возвращается 409. Существующие начисления и отменённая коммуналка сохраняются.',
        summary: 'Добавить недостающие начисления',
    )]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(
        required: ['periodMonth'],
        properties: [
            new OA\Property(property: 'periodMonth', description: 'Первое число выбранного месяца начисления', type: 'string', format: 'date', example: '2027-02-01'),
            new OA\Property(property: 'type', description: 'Аренда, коммуналка или обе строки одновременно.', type: 'string', enum: ['rent', 'utility', 'both']),
        ],
    ))]
    #[OA\Response(response: 201, description: 'Начисление создано', content: new OA\JsonContent(
        required: ['periodMonth'],
        properties: [new OA\Property(property: 'periodMonth', type: 'string', format: 'date')],
    ))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(response: 404, description: 'Договор не найден')]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    public function create(
        #[MapEntity(id: 'id')]
        Contract $contract,
        #[MapRequestPayload(acceptFormat: 'json')]
        ContractAccrualCreateInput $input,
        #[CurrentUser]
        User $actor,
        ContractAccrualService $accruals
    ): JsonResponse
    {
        $accruals->addAccrual($contract, $input->periodMonth, $actor, $input->type);

        return $this->json(['periodMonth' => $input->periodMonth], Response::HTTP_CREATED);
    }

    #[Route('/security-deposit', methods: ['POST'])]
    #[OA\Post(
        description: 'Юрист, бухгалтер, директор или администратор начисляет обеспечение в сумме подписанного договора за текущую дату по Москве. Действующее начисление исключает повторное создание.',
        summary: 'Начислить обеспечительный платёж',
    )]
    #[OA\Response(response: 201, description: 'Обеспечение начислено', content: new OA\JsonContent(
        required: ['amount'],
        properties: [new OA\Property(property: 'amount', type: 'string')],
    ))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(response: 404, description: 'Договор не найден')]
    #[OA\Response(response: 409, description: 'Договор не подписан, сумма нулевая или начисление уже существует')]
    public function addDeposit(
        #[MapEntity(id: 'id')]
        Contract $contract,
        #[CurrentUser]
        User $actor,
        ContractAccrualService $accruals
    ): JsonResponse
    {
        $accruals->addDeposit($contract, $actor);

        return $this->json(['amount' => $contract->getSecurityPayment()], Response::HTTP_CREATED);
    }

    #[Route('/{accrualId}', requirements: ['accrualId' => '\\d+'], methods: ['DELETE'])]
    #[OA\Delete(
        description: 'Администратор удаляет начисление любого типа без действующих оплат и зачётов. Строка исключается из расчётов, история сохраняется. За текущий период планировщик может снова начислить аренду и коммуналку.',
        summary: 'Удалить неоплаченное начисление',
    )]
    #[OA\Response(response: 204, description: 'Начисление удалено')]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(response: 404, description: 'Договор или начисление не найдено')]
    #[OA\Response(response: 409, description: 'Есть полная или частичная оплата либо зачёт')]
    public function deleteAccrual(
        #[MapEntity(id: 'id')]
        Contract $contract,
        int $accrualId,
        #[CurrentUser]
        User $actor,
        ContractAccrualService $accruals
    ): Response
    {
        $accruals->deleteAccrual($contract, $accrualId, $actor);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route('/{accrualId}/payments', requirements: ['accrualId' => '\\d+'], methods: ['POST'])]
    #[OA\Post(
        description: 'Бухгалтер, директор или администратор вносит платёж за выбранный месяц. При full=true сервер записывает непогашенный остаток датой в Москве. При превышении остатка аренды требуется confirmedAmount. Излишек пополняет кошелёк и сразу погашает непогашенные начисления аренды этого договора от ранних расчётных периодов к поздним. Возможен частичный зачёт. Остаток расходуется при создании новых начислений. Переплата обеспечения запрещена.',
        summary: 'Внести оплату начисления',
    )]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ContractPaymentInput'))]
    #[OA\Response(response: 201, description: 'Платёж записан. Возвращается вся сумма поступления', content: new OA\JsonContent(properties: [new OA\Property(property: 'amount', type: 'string')]))]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    #[OA\Response(response: 409, description: 'Учёт оплат ожидает обновления БД')]
    public function recordPayment(
        #[MapEntity(id: 'id')]
        Contract $contract,
        int $accrualId,
        #[MapRequestPayload(acceptFormat: 'json')]
        ContractPaymentInput $input,
        #[CurrentUser]
        User $actor,
        ContractAccrualService $accruals
    ): JsonResponse
    {
        return $this->json(['amount' => $accruals->recordPayment($contract, $accrualId, $input, $actor)], Response::HTTP_CREATED);
    }

    #[Route('/{accrualId}/deposit-credit', requirements: ['accrualId' => '\\d+'], methods: ['POST'])]
    #[OA\Post(description: 'Зачёт доступного обеспечения в начисление аренды. При недостатке зачёт частичный.', summary: 'Зачесть обеспечительный платёж')]
    #[OA\Response(response: 201, description: 'Зачтено', content: new OA\JsonContent(properties: [new OA\Property(property: 'amount', type: 'string')]))]
    public function creditSecurityDeposit(
        #[MapEntity(id: 'id')]
        Contract $contract,
        int $accrualId,
        #[CurrentUser]
        User $actor,
        ContractAccrualService $accruals
    ): JsonResponse
    {
        return $this->json(['amount' => $accruals->creditSecurityDeposit($contract, $accrualId, $actor)], Response::HTTP_CREATED);
    }

    #[Route('/{accrualId}/payments/cancel', requirements: ['accrualId' => '\\d+'], methods: ['POST'])]
    #[OA\Post(
        description: 'Одной операцией помечает на удаление все активные платежи начисления. Подтверждённые ID должны совпасть с текущим списком, а пользователь должен иметь право отменить каждый платёж. Отмена зачёта возвращает средства в кошелёк. Если после отмены остаток стал бы отрицательным, сервер вернёт 409.',
        summary: 'Отменить все платежи начисления',
    )]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ContractPaymentCancellationInput'))]
    #[OA\Response(response: 204, description: 'Платежи отменены')]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(response: 404, description: 'Договор или начисление отсутствует')]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    public function deleteAllPayments(
        #[MapEntity(id: 'id')]
        Contract $contract,
        int $accrualId,
        #[MapRequestPayload(acceptFormat: 'json')]
        ContractPaymentCancellationInput $input,
        #[CurrentUser]
        User $actor,
        ContractAccrualService $accruals
    ): Response
    {
        $accruals->deleteAllPayments($contract, $accrualId, $input->paymentIds, $actor);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route('/{accrualId}/payments/{paymentId}', requirements: ['accrualId' => '\\d+', 'paymentId' => '\\d+'], methods: ['DELETE'])]
    #[OA\Delete(
        description: 'Директор и администратор могут отменить оплату. Бухгалтер может отменить свой платёж в течение часа с момента его внесения.',
        summary: 'Удалить оплату начисления',
    )]
    #[OA\Response(response: 204, description: 'Оплата отменена')]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(response: 404, description: 'Договор, начисление или платёж отсутствует')]
    #[OA\Response(response: 409, description: 'Обеспечение или переплата уже использованы. Сначала отмените зачёт.')]
    public function deletePayment(
        #[MapEntity(id: 'id')]
        Contract $contract,
        int $accrualId,
        int $paymentId,
        #[CurrentUser]
        User $actor,
        ContractAccrualService $accruals
    ): Response
    {
        $accruals->deletePayment($contract, $accrualId, $paymentId, $actor);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route('/{accrualId}/utility/{status}', requirements: ['accrualId' => '\\d+', 'status' => 'partial|paid|cancelled'], methods: ['PUT'])]
    #[OA\Put(summary: 'Отметить оплату или отменить начисление коммуналки')]
    #[OA\Response(response: 204, description: 'Статус обновлён')]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    public function markUtilityAccrual(
        #[MapEntity(id: 'id')]
        Contract $contract,
        int $accrualId,
        string $status,
        #[CurrentUser]
        User $actor,
        ContractAccrualService $accruals
    ): Response
    {
        $accruals->markUtilityAccrual($contract, $accrualId, UtilityAccrualStatus::from($status), $actor);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route('/{accrualId}/corrections', requirements: ['accrualId' => '\\d+'], methods: ['POST'])]
    #[OA\Post(
        description: 'Только администратор может задать итоговую сумму аренды или обеспечения через manual, включая оплаченные и прошедшие периоды. Оплаты сохраняются. Переплата при уменьшении аренды автоматически распределяется по неоплаченным начислениям аренды того же договора от старых к новым. Несовпадение expectedAmount или отрицательный остаток кошелька после изменения даёт 409. Скидка и полное начисление доступны директору и администратору. Для скидки сначала отмените все оплаты и зачёты по начислению. Даже частичная оплата блокирует скидку (409). Юрист может применить скидку и восстановить исходную долю по договорному начислению каникул до даты их окончания включительно.',
        summary: 'Скорректировать или восстановить начисление',
    )]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ContractAccrualCorrectionInput'))]
    #[OA\Response(response: 204, description: 'Корректировка применена')]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(response: 404, description: 'Договор или денежное начисление не найдено')]
    public function correct(
        #[MapEntity(id: 'id')]
        Contract $contract,
        int $accrualId,
        #[MapRequestPayload(acceptFormat: 'json')]
        ContractAccrualCorrectionInput $input,
        #[CurrentUser]
        User $actor,
        ContractAccrualService $accruals
    ): Response
    {
        $accruals->correct($contract, $accrualId, $input, $actor);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
