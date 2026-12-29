<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\ContractAmendmentInput;
use App\Dto\ContractAnnulmentInput;
use App\Dto\ContractIndexationInput;
use App\Dto\ContractInput;
use App\Dto\ContractListQuery;
use App\Entity\Contract;
use App\Entity\User;
use App\Service\ContractService;
use App\Service\RegistryRestoration;
use OpenApi\Attributes as OA;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/contracts')]
#[OA\Tag(name: 'Договоры')]
final class ContractController extends AbstractController
{
    #[Route('', methods: ['GET'])]
    #[OA\Get(description: 'Пагинация по 20 записей. Фильтры status (all, active, upcoming, finished, cancelled), objectId, renterId, spaceId, expiryFrom/expiryTo (границы периода действия: пересечение с арендой хотя бы на один день, включительно; окончание учитывает дату аннулирования, отменённые до начала договоры исключены); query — номер, арендатор, помещение. Сортировка expiryDate, id.', summary: 'Реестр договоров')]
    #[OA\Response(response: 200, description: 'Список', content: new OA\JsonContent(ref: '#/components/schemas/ContractList'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    public function list(
        #[MapQueryString]
        ContractListQuery $input,
        ContractService $contracts
    ): JsonResponse
    {
        if ($input->showDeleted) {
            $this->denyAccessUnlessGranted('ROLE_ADMIN');
        }

        return $this->json($contracts->list($input));
    }

    #[Route('/{id}', requirements: ['id' => '\\d+'], methods: ['GET'])]
    #[OA\Get(summary: 'Contract show')]
    #[OA\Response(response: 200, description: 'Договор', content: new OA\JsonContent(ref: '#/components/schemas/Contract'))]
    public function show(
        #[MapEntity(id: 'id')]
        Contract $contract,
        ContractService $contracts
    ): JsonResponse
    {
        return $this->json($contracts->present($contract, includeSecurityBalance: true));
    }

    #[Route('/signing-preview', methods: ['POST'])]
    #[IsGranted('RENTAL_REGISTRY_EDIT')]
    #[OA\Post(description: 'Обычные начисления рассчитываются до текущего месяца, не ранее декабря 2026. При каникулах в расчёт включается весь договорный график, в том числе будущие месяцы. Не создаёт договор и начисления. confirmation передаётся в последующее создание; изменение условий или даты расчёта требует нового подтверждения.', summary: 'Расчёт перед созданием подписанного договора')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ContractInput'))]
    #[OA\Response(response: 200, description: 'Расчёт и подтверждение', content: new OA\JsonContent(ref: '#/components/schemas/ContractSigningPreview'))]
    public function creationSigningPreview(
        #[MapRequestPayload(acceptFormat: 'json')]
        ContractInput $input,
        ContractService $contracts
    ): JsonResponse
    {
        return $this->json($contracts->signingPreview($input));
    }

    #[Route('/{id}/signing-preview', requirements: ['id' => '\\d+'], methods: ['POST'])]
    #[IsGranted('RENTAL_REGISTRY_EDIT')]
    #[OA\Post(description: 'Расчёт не меняет черновик. При подписании обычные начисления до текущего месяца выполняются в той же транзакции. Уже созданный график каникул сохраняется. Неполные месяцы — пропорционально дням, округление HALF_UP до копеек.', summary: 'Расчёт перед подписанием черновика')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ContractInput'))]
    #[OA\Response(response: 200, description: 'Расчёт и подтверждение', content: new OA\JsonContent(ref: '#/components/schemas/ContractSigningPreview'))]
    public function signingPreview(
        #[MapEntity(id: 'id')]
        Contract $contract,
        #[MapRequestPayload(acceptFormat: 'json')]
        ContractInput $input,
        ContractService $contracts
    ): JsonResponse
    {
        return $this->json($contracts->signingPreview($input, $contract));
    }

    #[Route('', methods: ['POST'])]
    #[IsGranted('RENTAL_REGISTRY_EDIT')]
    #[OA\Post(description: 'Первый договор атомарно создаёт Space. Положительная площадь для нового помещения требуется при usesArea=true. Иначе сервер использует 0. previousContractId создаёт следующий договор на прежнем Space без разрыва и с тем же режимом учёта площади, пока Space не освобождён. При нехватке площади для нового помещения ошибка square содержит максимально допустимую площадь. isSigned по умолчанию true; false создаёт редактируемый черновик. Договорные каникулы начисляются при создании в одной транзакции независимо от подписания.', summary: 'Создать договор вместе с помещением или перезаключить')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ContractInput'))]
    #[OA\Response(response: 201, description: 'Создан', content: new OA\JsonContent(ref: '#/components/schemas/Contract'))]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    public function create(
        #[MapRequestPayload(acceptFormat: 'json')]
        ContractInput $input,
        #[CurrentUser]
        User $actor,
        ContractService $contracts
    ): JsonResponse
    {
        return $this->json($contracts->present($contracts->save($input, actor: $actor), includeSecurityBalance: true), 201);
    }

    #[Route('/{id}', requirements: ['id' => '\\d+'], methods: ['PUT'])]
    #[IsGranted('RENTAL_REGISTRY_EDIT')]
    #[OA\Put(description: 'Полная замена реквизитов. До подписания допустимо изменение объекта, типа и площади с переносом резерва и проверкой остатка. Для типа без площади переданное значение игнорируется. После подписания для смены режима учёта площади нужен отдельный договор. Для общего Space создаётся отдельный Space, сохраняя другие договоры. После подписания объект фиксирован. Дату окончания аренды можно исправить с проверкой периодов договоров этого помещения. Изменение площади обновляет тот же Space. Увеличить её можно на свободный остаток объекта, уменьшить — до любого положительного значения. Черновые изменения не архивируются. Подписание isSigned=true необратимо; попытка снять подпись возвращает 409. Название помещения можно менять и после подписания. Изменение обеспечения пересчитывает его начисление. Изменение ставки пересчитывает текущий и будущие периоды. Ручные суммы, скидки, каникулы и оплаты сохраняются. Изменение порядка или дня оплаты сразу обновляет срок текущих и будущих непогашенных начислений. Периодичность сохранённого договора менять нельзя.', summary: 'Исправить договор')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ContractInput'))]
    #[OA\Response(response: 200, description: 'Сохранён', content: new OA\JsonContent(ref: '#/components/schemas/Contract'))]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    public function update(
        #[MapEntity(id: 'id')]
        Contract $contract,
        #[MapRequestPayload(acceptFormat: 'json')]
        ContractInput $input,
        #[CurrentUser]
        User $actor,
        ContractService $contracts
    ): JsonResponse
    {
        return $this->json($contracts->present($contracts->save($input, $actor, $contract), includeSecurityBalance: true));
    }

    #[Route('/{id}/annulment', requirements: ['id' => '\\d+'], methods: ['PUT'])]
    #[IsGranted('RENTAL_REGISTRY_EDIT')]
    #[OA\Put(description: 'Дата включена в аренду; площадь освобождается на следующий день. До начала аренды договор отменяется без занятости площади. Сокращение квартала или года пересчитывает затронутую базовую аренду. Для последнего неполного кредитного периода срок оплаты отсчитывается от окончания.', summary: 'Аннулировать указанной датой')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ContractAnnulmentInput'))]
    #[OA\Response(response: 200, description: 'Договор', content: new OA\JsonContent(ref: '#/components/schemas/Contract'))]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    public function annul(
        #[MapEntity(id: 'id')]
        Contract $contract,
        #[MapRequestPayload(acceptFormat: 'json')]
        ContractAnnulmentInput $input,
        #[CurrentUser]
        User $actor,
        ContractService $contracts
    ): JsonResponse
    {
        return $this->json($contracts->present($contracts->annul($contract, new \DateTimeImmutable($input->annulmentDate), $actor), includeSecurityBalance: true));
    }

    #[Route('/{id}/amendment', requirements: ['id' => '\\d+'], methods: ['PUT'])]
    #[IsGranted('RENTAL_REGISTRY_EDIT')]
    #[OA\Put(description: 'Можно изменить арендатора, окончание аренды, платёж за период, порядок и день оплаты и отметку индексации при перезаключении. Изменения действуют сразу; история сохраняется только для подписанного договора. Изменённая сумма пересчитывает текущий и будущие периоды. Скидки, ручные суммы, график каникул и оплаты сохраняются. Порядок и день оплаты применяются к текущим и будущим непогашенным начислениям сразу.', summary: 'Изменить условия договора')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ContractAmendmentInput'))]
    #[OA\Response(response: 200, description: 'Договор', content: new OA\JsonContent(ref: '#/components/schemas/Contract'))]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    public function amend(
        #[MapEntity(id: 'id')]
        Contract $contract,
        #[MapRequestPayload(acceptFormat: 'json')]
        ContractAmendmentInput $input,
        #[CurrentUser]
        User $actor,
        ContractService $contracts
    ): JsonResponse
    {
        return $this->json($contracts->present($contracts->amend($contract, $input, $actor), includeSecurityBalance: true));
    }

    #[Route('/{id}/indexation', requirements: ['id' => '\\d+'], methods: ['POST'])]
    #[IsGranted('RENTAL_REGISTRY_EDIT')]
    #[OA\Post(description: 'Сумма меняется сразу. valid_from — время сохранения; increaseDate — реквизит и начало отсчёта напоминаний. Номер и остальные реквизиты договора не меняются. Деньги округляются HALF_UP до копеек, обратный процент — до 6 знаков. Периодичность создаёт только напоминания, не автоматические повышения. Новая сумма применяется к начислениям со следующего расчётного периода.', summary: 'Индексировать договор с сохранением истории')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ContractIndexationInput'))]
    #[OA\Response(response: 200, description: 'Договор', content: new OA\JsonContent(ref: '#/components/schemas/Contract'))]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    public function index(
        #[MapEntity(id: 'id')]
        Contract $contract,
        #[MapRequestPayload(acceptFormat: 'json')]
        ContractIndexationInput $input,
        #[CurrentUser]
        User $actor,
        ContractService $contracts
    ): JsonResponse
    {
        return $this->json($contracts->present($contracts->index($contract, $input, $actor), includeSecurityBalance: true));
    }

    #[Route('/{id}', requirements: ['id' => '\\d+'], methods: ['DELETE'])]
    #[IsGranted('RENTAL_REGISTRY_EDIT')]
    #[OA\Delete(description: 'Помечает неподписанный договор удалённым; если не осталось других договоров, помещение тоже помечается удалённым. Площадь освобождается. Подписанный договор — 409. Строки и история сохраняются.', summary: 'Пометить черновик удалённым')]
    #[OA\Response(response: 204, description: 'Помечено удалённым')]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    public function remove(
        #[MapEntity(id: 'id')]
        Contract $contract,
        ContractService $contracts
    ): Response
    {
        $contracts->remove($contract);

        return new Response(status: 204);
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
        $restoration->restore(Contract::class, $id);

        return new Response(null, 204);
    }
}
