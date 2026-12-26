<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\ObjectTaxAccrualInput;
use App\Dto\ObjectTaxInput;
use App\Dto\ObjectTaxPaymentInput;
use App\Dto\ObjectTaxPeriod;
use App\Dto\ObjectTaxReportQuery;
use App\Dto\TaxInput;
use App\Entity\ObjectTax;
use App\Entity\ObjectTaxPayment;
use App\Entity\RentalObject;
use App\Entity\Tax;
use App\Entity\User;
use App\Security\ObjectTaxVoter;
use App\Service\ObjectTaxAccrualService;
use App\Service\ObjectTaxPaymentService;
use App\Service\ObjectTaxReportService;
use App\Service\ObjectTaxService;
use App\Service\TaxService;
use OpenApi\Attributes as OA;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route(format: 'json')]
#[OA\Tag(name: 'Имущественные начисления')]
final class ObjectTaxController extends AbstractController
{
    private const string TYPES = '/api/taxes';
    private const string OBJECT_TAXES = '/api/objects/{objectId<\d+>}/taxes';

    public function __construct(
        private readonly TaxService $types,
        private readonly ObjectTaxService $assignments,
        private readonly ObjectTaxAccrualService $accruals,
        private readonly ObjectTaxPaymentService $payments
    )
    {
    }

    #[Route(self::TYPES, methods: ['GET'])]
    #[OA\Get(summary: 'Общий справочник типов имущественных начислений')]
    #[OA\Response(response: 200, description: 'Типы и права редактирования', content: new OA\JsonContent(ref: '#/components/schemas/TaxList'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    public function listTypes(
        #[MapQueryParameter]
        string $query = '',
        #[MapQueryParameter]
        ?int $excludeLinkedObjectId = null,
    ): JsonResponse {
        $locked = array_fill_keys($this->types->lockedTypeIds(), true);
        $items = [];
        foreach ($this->types->list($query, $excludeLinkedObjectId) as $type) {
            $items[] = [...$this->presentType($type), 'periodLocked' => isset($locked[$type->id])];
        }

        return $this->json([
            'items' => $items,
            'canCreateTypes' => $this->isGranted(ObjectTaxVoter::CREATE_TYPE),
            'canEditTypes' => $this->isGranted(ObjectTaxVoter::EDIT_TYPE),
            'today' => $this->payments->today()->format('Y-m-d'),
        ]);
    }

    #[Route('/api/object-tax-accruals', methods: ['GET'])]
    #[OA\Get(summary: 'Все периоды имущественных начислений')]
    #[OA\Response(response: 200, description: 'Начисления и ожидаемые периоды', content: new OA\JsonContent(ref: '#/components/schemas/ObjectTaxAccrualGroupList'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    public function listAccrualGroups(): JsonResponse
    {
        return $this->overview();
    }

    #[Route('/api/object-tax-accruals/summary', methods: ['GET'])]
    #[IsGranted(ObjectTaxVoter::VIEW_REPORT)]
    #[OA\Get(summary: 'Сводка имущественных начислений для дашборда')]
    #[OA\Response(response: 200, description: 'Начислено, оплачено и просрочено', content: new OA\JsonContent(ref: '#/components/schemas/ObjectTaxReportSummary'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    public function reportSummary(
        ObjectTaxReportService $report,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)]
        ObjectTaxReportQuery $query = new ObjectTaxReportQuery()
    ): JsonResponse
    {
        return $this->json($report->summarize($query));
    }

    #[Route(self::TYPES, methods: ['POST'])]
    #[IsGranted(ObjectTaxVoter::CREATE_TYPE)]
    #[OA\Post(summary: 'Добавить тип имущественного начисления', description: 'Бухгалтер, директор, администратор или суперадминистратор.')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/TaxInput'))]
    #[OA\Response(response: 201, description: 'Тип создан', content: new OA\JsonContent(ref: '#/components/schemas/Tax'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(ref: '#/components/responses/NotFound', response: 404)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    public function createType(#[MapRequestPayload(acceptFormat: 'json')] TaxInput $input): JsonResponse
    {
        return $this->json($this->presentType($this->types->save($input)), Response::HTTP_CREATED);
    }

    #[Route(self::TYPES.'/{typeId<\d+>}', methods: ['PUT'])]
    #[IsGranted(ObjectTaxVoter::EDIT_TYPE)]
    #[OA\Put(summary: 'Изменить тип имущественного начисления', description: 'Администратор или суперадминистратор. Периодичность фиксируется первым начислением.')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/TaxInput'))]
    #[OA\Response(response: 200, description: 'Тип изменён', content: new OA\JsonContent(ref: '#/components/schemas/Tax'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(ref: '#/components/responses/NotFound', response: 404)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    public function updateType(int $typeId, #[MapRequestPayload(acceptFormat: 'json')] TaxInput $input): JsonResponse
    {
        return $this->json($this->presentType($this->types->save($input, $this->types->get($typeId))));
    }

    #[Route(self::OBJECT_TAXES, methods: ['GET'])]
    #[OA\Get(summary: 'Имущественные обязательства объекта и их начисления')]
    #[OA\Response(response: 200, description: 'Обязательства и расчётные периоды', content: new OA\JsonContent(ref: '#/components/schemas/ObjectTaxAccrualGroupList'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/NotFound', response: 404)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    public function listObjectTaxes(
        #[MapEntity(id: 'objectId')]
        RentalObject $object
    ): JsonResponse
    {
        return $this->overview($object);
    }

    #[Route(self::OBJECT_TAXES, methods: ['POST'])]
    #[IsGranted(ObjectTaxVoter::LINK)]
    #[OA\Post(summary: 'Привязать тип начисления к объекту')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ObjectTaxInput'))]
    #[OA\Response(response: 201, description: 'Привязка добавлена', content: new OA\JsonContent(ref: '#/components/schemas/ObjectTax'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(ref: '#/components/responses/NotFound', response: 404)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    public function createAssignment(
        #[MapEntity(id: 'objectId')]
        RentalObject $object,
        #[MapRequestPayload(acceptFormat: 'json')]
        ObjectTaxInput $input,
    ): JsonResponse {
        return $this->json($this->presentObjectTax($this->assignments->save($object, $input)), Response::HTTP_CREATED);
    }

    #[Route(self::OBJECT_TAXES.'/{objectTaxId<\d+>}', methods: ['PUT'])]
    #[IsGranted(ObjectTaxVoter::EDIT_LINK)]
    #[OA\Put(summary: 'Изменить получателя и условия привязки типа начисления')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ObjectTaxInput'))]
    #[OA\Response(response: 200, description: 'Привязка изменена', content: new OA\JsonContent(ref: '#/components/schemas/ObjectTax'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(ref: '#/components/responses/NotFound', response: 404)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    public function updateAssignment(
        #[MapEntity(id: 'objectId')]
        RentalObject $object,
        int $objectTaxId,
        #[MapRequestPayload(acceptFormat: 'json')]
        ObjectTaxInput $input,
    ): JsonResponse {
        $assignment = $this->assignments->get($object, $objectTaxId);

        return $this->json($this->presentObjectTax($this->assignments->save($object, $input, $assignment)));
    }

    #[Route(self::OBJECT_TAXES.'/{objectTaxId<\d+>}', methods: ['DELETE'])]
    #[IsGranted(ObjectTaxVoter::UNLINK)]
    #[OA\Delete(summary: 'Удалить связь объекта с типом начисления', description: 'Директор, администратор или суперадминистратор. История начислений и оплат сохраняется.')]
    #[OA\Response(response: 204, description: 'Связь удалена')]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(ref: '#/components/responses/NotFound', response: 404)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    public function deleteAssignment(#[MapEntity(id: 'objectId')] RentalObject $object, int $objectTaxId): Response
    {
        $this->assignments->unlink($this->assignments->get($object, $objectTaxId));

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route(self::OBJECT_TAXES.'/{objectTaxId<\d+>}/accruals', methods: ['GET'])]
    #[OA\Get(summary: 'Начисления и ожидаемые периоды типа', description: 'Кредитное начисление ожидается с начала следующего календарного периода, авансовое — с начала текущего, с учётом даты начала действия. Даты и статус определяются по Москве. Дедлайн включает платежи за саму дату.')]
    #[OA\Response(response: 200, description: 'Начисления и ожидаемые периоды', content: new OA\JsonContent(ref: '#/components/schemas/ObjectTaxPeriodList'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/NotFound', response: 404)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    public function listAccruals(
        #[MapEntity(id: 'objectId')]
        RentalObject $object,
        int $objectTaxId
    ): JsonResponse
    {
        $assignment = $this->assignments->get($object, $objectTaxId);
        $accruals = $this->accruals->byObjectTax([$assignment])[$objectTaxId] ?? [];
        $payments = $this->payments->byAccrual($accruals);
        $today = $this->payments->today();
        $items = [];
        foreach ($this->accruals->periods($assignment, $accruals, $today) as $period) {
            $items[] = $this->presentPeriod($period, null === $period->accrual ? [] : ($payments[$period->accrual->id] ?? []), $today);
        }

        return $this->json(['items' => $items, 'today' => $today->format('Y-m-d')]);
    }

    #[Route(self::OBJECT_TAXES.'/{objectTaxId<\d+>}/accruals', methods: ['POST'])]
    #[IsGranted(ObjectTaxVoter::POST)]
    #[OA\Post(summary: 'Начислить или начислить и оплатить', description: 'Бухгалтер, администратор или суперадминистратор. Вложенная оплата и начисление записываются одной транзакцией. По одному типу на объекте возможно одно начисление за календарный период.')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ObjectTaxAccrualInput'))]
    #[OA\Response(response: 201, description: 'Начисление создано', content: new OA\JsonContent(ref: '#/components/schemas/ObjectTaxCreated'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(ref: '#/components/responses/NotFound', response: 404)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    public function createAccrual(
        #[MapEntity(id: 'objectId')]
        RentalObject $object,
        int $objectTaxId,
        #[MapRequestPayload(acceptFormat: 'json')]
        ObjectTaxAccrualInput $input,
        #[CurrentUser]
        User $actor
    ): JsonResponse
    {
        $accrual = $this->accruals->create($this->assignments->get($object, $objectTaxId), $input, $actor);

        return $this->json(['id' => $accrual->id], Response::HTTP_CREATED);
    }

    #[Route(self::OBJECT_TAXES.'/{objectTaxId<\d+>}/accruals/{accrualId<\d+>}/payments', methods: ['POST'])]
    #[IsGranted(ObjectTaxVoter::POST)]
    #[OA\Post(summary: 'Внести оплату по имущественному начислению', description: 'Сумма больше нуля. Указывается фактическая дата платежа; у начисления может быть несколько оплат.')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ObjectTaxPaymentInput'))]
    #[OA\Response(response: 201, description: 'Оплата внесена', content: new OA\JsonContent(ref: '#/components/schemas/ObjectTaxCreated'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(ref: '#/components/responses/NotFound', response: 404)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    public function createPayment(
        #[MapEntity(id: 'objectId')]
        RentalObject $object,
        int $objectTaxId,
        int $accrualId,
        #[MapRequestPayload(acceptFormat: 'json')]
        ObjectTaxPaymentInput $input,
        #[CurrentUser]
        User $actor
    ): JsonResponse
    {
        $accrual = $this->accruals->get($this->assignments->get($object, $objectTaxId), $accrualId);
        $payment = $this->payments->create($accrual, $input, $actor);

        return $this->json(['id' => $payment->id], Response::HTTP_CREATED);
    }

    #[Route(self::OBJECT_TAXES.'/{objectTaxId<\d+>}/accruals/{accrualId<\d+>}/payments/{paymentId<\d+>}', methods: ['DELETE'])]
    #[IsGranted(ObjectTaxVoter::DELETE_PAYMENT)]
    #[OA\Delete(summary: 'Удалить оплату по имущественному начислению', description: 'Администратор или суперадминистратор. Удалённая оплата исключается из расчёта сальдо.')]
    #[OA\Response(response: 204, description: 'Оплата удалена')]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(ref: '#/components/responses/NotFound', response: 404)]
    public function deletePayment(
        #[MapEntity(id: 'objectId')]
        RentalObject $object,
        int $objectTaxId,
        int $accrualId,
        int $paymentId
    ): Response
    {
        $accrual = $this->accruals->get($this->assignments->get($object, $objectTaxId), $accrualId);
        $this->payments->delete($accrual, $paymentId);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    private function overview(?RentalObject $object = null): JsonResponse
    {
        $objectTaxes = $this->assignments->list($object);
        $accruals = $this->accruals->byObjectTax($objectTaxes);
        $payments = $this->payments->byAccrual(array_merge(...array_values($accruals)));
        $today = $this->payments->today();
        $items = [];
        foreach ($objectTaxes as $objectTax) {
            $saved = $accruals[$objectTax->id] ?? [];
            if ($objectTax->isDeleted() && [] === $saved) {
                continue;
            }

            $periods = [];
            foreach ($this->accruals->periods($objectTax, $saved, $today) as $period) {
                $periods[] = $this->presentPeriod($period, $payments[$period->accrual?->id ?? 0] ?? [], $today);
            }
            $items[] = [...$this->presentObjectTax($objectTax), 'periods' => $periods];
        }

        return $this->json([
            'items' => $items,
            'canPost' => $this->isGranted(ObjectTaxVoter::POST),
            'canLink' => $this->isGranted(ObjectTaxVoter::LINK),
            'canEditLink' => $this->isGranted(ObjectTaxVoter::EDIT_LINK),
            'canUnlink' => $this->isGranted(ObjectTaxVoter::UNLINK),
            'canCreateTypes' => $this->isGranted(ObjectTaxVoter::CREATE_TYPE),
            'today' => $today->format('Y-m-d'),
        ]);
    }

    private function presentType(Tax $type): array
    {
        return [
            'id' => $type->id,
            'name' => $type->name,
            'period' => $type->period->calendarPeriod()->value,
            'periodId' => $type->period->id,
            'paymentOrder' => $type->paymentOrder->value,
            'paymentDueDay' => $type->paymentDueDay,
            'paymentDueLastDay' => $type->paymentDueLastDay,
        ];
    }

    private function presentObjectTax(ObjectTax $assignment): array
    {
        return [
            ...$this->presentType($assignment->tax),
            'id' => $assignment->id,
            'taxId' => $assignment->tax->id,
            'objectId' => $assignment->object->getId(),
            'objectName' => $assignment->object->getName(),
            'contractorId' => $assignment->contractor->getId(),
            'counterparty' => $assignment->contractor->getName(),
            'linked' => !$assignment->isDeleted(),
            'active' => $assignment->active,
            'validFrom' => $assignment->validFrom->format('Y-m-d'),
            'validUntil' => $assignment->validUntil?->format('Y-m-d'),
        ];
    }

    /** @param list<ObjectTaxPayment> $payments */
    private function presentPeriod(ObjectTaxPeriod $period, array $payments, \DateTimeImmutable $today): array
    {
        $date = $period->periodStart->format('Y-m-d');
        $result = [
            'id' => $date,
            'periodStart' => $date,
            'coverageStart' => $period->coverageStart->format('Y-m-d'),
            'periodEnd' => $period->periodEnd->format('Y-m-d'),
            'expectedOn' => $period->expectedOn->format('Y-m-d'),
            'paymentDueDate' => $period->paymentDueDate?->format('Y-m-d'),
        ];
        $accrual = $period->accrual;
        if (null === $accrual) {
            return [...$result, 'status' => $period->expectedOn <= $today ? 'missing' : 'expected', 'accrual' => null];
        }

        $balance = $this->payments->balance($accrual, $payments, $today);
        $status = $this->payments->status($accrual, $balance, $today);

        return [...$result, 'status' => $status, 'accrual' => [
            'id' => $accrual->id,
            'amount' => $accrual->amount,
            'createdOn' => $accrual->createdAt->setTimezone(new \DateTimeZone('Europe/Moscow'))->format('Y-m-d'),
            'paidAmount' => $balance->paidAmount,
            'outstandingAmount' => $balance->outstandingAmount,
            'outstandingAtDeadline' => $balance->outstandingAtDeadline,
            'payments' => array_map($this->presentPayment(...), $payments),
        ]];
    }

    private function presentPayment(ObjectTaxPayment $payment): array
    {
        $actor = $payment->createdBy;

        return [
            'id' => $payment->id,
            'paymentSum' => $payment->paymentSum,
            'paymentDate' => $payment->paymentDate->format('Y-m-d'),
            'createdByName' => trim($actor->getFirstName().' '.$actor->getLastName()) ?: $actor->getEmail(),
        ];
    }
}
