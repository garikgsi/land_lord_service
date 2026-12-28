<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Dto\ObjectTaxAccrualInput;
use App\Dto\ObjectTaxInput;
use App\Dto\ObjectTaxPaymentInput;
use App\Dto\TaxInput;
use App\Entity\Contractor;
use App\Entity\ContractPaymentOrder;
use App\Entity\ContractPaymentPeriod;
use App\Entity\LandLord;
use App\Entity\ObjectTax;
use App\Entity\ObjectTaxAccrual;
use App\Entity\ObjectTaxPayment;
use App\Entity\Period;
use App\Entity\RentalObject;
use App\Entity\Tax;
use App\Entity\User;
use App\Exception\InputException;
use App\Security\ObjectTaxVoter;
use App\Security\Role;
use App\Service\ContractorService;
use App\Service\ObjectTaxAccrualService;
use App\Service\ObjectTaxPaymentService;
use App\Service\ObjectTaxService;
use App\Service\RoleCalendarService;
use App\Service\ServiceSettingsService;
use App\Service\TaxService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

final class ObjectTaxTest extends TestCase
{
    public function testCreditQuarterIncludingPartialFirstAndLastPeriods(): void
    {
        $em = $this->createStub(EntityManagerInterface::class);
        $clock = new MockClock('2027-04-01 10:00:00 Europe/Moscow');
        $payments = new ObjectTaxPaymentService($em, $clock, $this->calendar($em));
        $service = new ObjectTaxAccrualService($em, $payments, $clock, $this->calendar($em));
        $assignment = $this->assignment($this->type());
        $assignment->validUntil = new \DateTimeImmutable('2027-04-15');

        [$second, $first] = $service->periods($assignment, [], $payments->today());

        self::assertSame('2027-01-01', $first->periodStart->format('Y-m-d'));
        self::assertSame('2027-02-12', $first->coverageStart->format('Y-m-d'));
        self::assertSame('2027-03-31', $first->periodEnd->format('Y-m-d'));
        self::assertEquals($payments->today(), $first->expectedOn);
        self::assertSame('2027-04-30', $first->paymentDueDate?->format('Y-m-d'));
        self::assertSame('2027-04-15', $second->periodEnd->format('Y-m-d'));
        self::assertSame('2027-07-01', $second->expectedOn->format('Y-m-d'));
        self::assertEquals([$second->periodStart, $first->periodStart], array_column($service->periods($assignment, [], new \DateTimeImmutable('2027-07-01')), 'periodStart'));

        $assignment->active = false;
        self::assertSame([], $service->periods($assignment, [], $payments->today()));
    }

    public function testMonthlyAdvanceAndMissingReferenceDeadline(): void
    {
        $em = $this->createStub(EntityManagerInterface::class);
        $clock = new MockClock('2027-02-11 21:00:00 UTC');
        $payments = new ObjectTaxPaymentService($em, $clock, $this->calendar($em));
        $service = new ObjectTaxAccrualService($em, $payments, $clock, $this->calendar($em));
        $type = $this->type();
        $type->period = new Period(1, 'Месяц');
        $type->paymentOrder = ContractPaymentOrder::Advance;
        $type->paymentDueDay = null;

        self::assertSame('2027-02-12', $payments->today()->format('Y-m-d'));
        self::assertSame([], $service->periods($this->assignment($type), [], new \DateTimeImmutable('2027-02-11')));
        [$period] = $service->periods($this->assignment($type), [], $payments->today());
        self::assertSame('2027-02-12', $period->expectedOn->format('Y-m-d'));
        self::assertNull($period->paymentDueDate);

        $type->paymentDueLastDay = true;
        [$period] = $service->periods($this->assignment($type), [], $payments->today());
        self::assertSame('2027-02-28', $period->paymentDueDate?->format('Y-m-d'));
    }

    public function testAccrualAndPaymentArePersistedInOneTransactionWithTheSelectedDeadline(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findOneBy')->willReturn(null);
        $em->expects(self::once())->method('getRepository')->with(ObjectTaxAccrual::class)->willReturn($repository);
        $clock = new MockClock('2027-06-01 12:00:00 Europe/Moscow');
        $service = new ObjectTaxAccrualService(
            $em,
            new ObjectTaxPaymentService($em, $clock, $this->calendar($em)),
            $clock,
            $this->calendar($em),
        );
        $type = $this->type();
        $actor = new User('accountant@example.com');
        $assignment = $this->assignment($type);
        (new \ReflectionProperty(ObjectTax::class, 'id'))->setValue($assignment, 17);
        $saved = [];
        $transaction = false;
        $em->expects(self::exactly(3))->method('refresh')->willReturnCallback(
            static function (object $entity, LockMode $lock) use ($assignment, $type): void {
                self::assertSame($entity === $type ? LockMode::PESSIMISTIC_WRITE : LockMode::PESSIMISTIC_READ, $lock);
                self::assertContains($entity, [$assignment->object, $assignment, $type]);
            },
        );
        $em->expects(self::once())->method('wrapInTransaction')->willReturnCallback(
            static function (callable $operation) use (&$transaction, $em): ObjectTaxAccrual {
                $transaction = true;

                return $operation($em);
            },
        );
        $em->expects(self::exactly(2))->method('persist')->willReturnCallback(static function (object $entity) use (&$saved, &$transaction): void {
            self::assertTrue($transaction);
            $saved[] = $entity;
        });
        $em->expects(self::never())->method('flush');

        $accrual = $service->create($assignment, new ObjectTaxAccrualInput(
            '2027-01-01',
            '2027-05-28',
            '100.05',
            new ObjectTaxPaymentInput('2027-05-28', '40.00'),
        ), $actor);

        self::assertSame($accrual, $saved[0]);
        self::assertInstanceOf(ObjectTaxPayment::class, $saved[1]);
        self::assertSame($accrual, $saved[1]->objectTaxAccrual);
        self::assertSame($actor, $saved[1]->createdBy);
        self::assertSame('40.00', $saved[1]->paymentSum);
        self::assertSame('2027-05-28', $accrual->paymentDueDate->format('Y-m-d'));
        self::assertSame('2027-04-01', $accrual->expectedOn->format('Y-m-d'));

        $assignment->markDeleted();
        $history = $service->periods($assignment, [$accrual], $clock->now());
        self::assertCount(1, $history);
        [$historic] = $history;
        self::assertSame($accrual, $historic->accrual);
        self::assertSame('2027-05-28', $historic->paymentDueDate?->format('Y-m-d'));
    }

    public function testInvalidFirstPaymentDoesNotPersistTheAccrual(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $repository = $this->createStub(EntityRepository::class);
        $em->method('getRepository')->willReturn($repository);
        $em->method('wrapInTransaction')->willReturnCallback(static fn (callable $operation) => $operation($em));
        $em->expects(self::never())->method('persist');
        $em->expects(self::never())->method('flush');
        $clock = new MockClock('2027-06-01 12:00:00 Europe/Moscow');
        $service = new ObjectTaxAccrualService(
            $em,
            new ObjectTaxPaymentService($em, $clock, $this->calendar($em)),
            $clock,
            $this->calendar($em),
        );

        $this->expectException(InputException::class);
        $service->create($this->assignment($this->type()), new ObjectTaxAccrualInput(
            '2027-01-01',
            '2027-05-28',
            '100.05',
            new ObjectTaxPaymentInput('2027-06-02', '40.00'),
        ), new User('accountant@example.com'));
    }

    public function testBalanceUsesActualPaymentDatesEvenAfterTheDebtIsCleared(): void
    {
        $em = $this->createStub(EntityManagerInterface::class);
        $clock = new MockClock('2027-05-29 09:00:00 Europe/Moscow');
        $service = new ObjectTaxPaymentService($em, $clock, $this->calendar($em));
        $type = $this->type();
        $actor = new User('accountant@example.com');
        $date = static fn (string $value) => new \DateTimeImmutable($value);
        $accrual = new ObjectTaxAccrual(
            $this->assignment($type),
            $date('2027-01-01'),
            $date('2027-02-12'),
            $date('2027-03-31'),
            $date('2027-04-01'),
            $date('2027-05-28'),
            '100.05',
            $actor,
            $clock->now(),
        );
        $payments = [
            new ObjectTaxPayment($accrual, $date('2027-05-20'), '30.10', $actor, $clock->now()),
            new ObjectTaxPayment($accrual, $date('2027-05-28'), '30.00', $actor, $clock->now()),
            new ObjectTaxPayment($accrual, $date('2027-05-29'), '39.95', $actor, $clock->now()),
        ];

        $early = $service->balance($accrual, $payments, $date('2027-05-27'));
        self::assertSame('69.95', $early->outstandingAmount);
        self::assertNull($early->outstandingAtDeadline);

        $deadline = $service->balance($accrual, $payments, $date('2027-05-28'));
        self::assertSame('39.95', $deadline->outstandingAmount);
        self::assertSame('39.95', $deadline->outstandingAtDeadline);

        $settled = $service->balance($accrual, $payments, $service->today());
        self::assertSame('100.05', $settled->paidAmount);
        self::assertSame('0.00', $settled->outstandingAmount);
        self::assertSame('39.95', $settled->outstandingAtDeadline);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testPaymentDeletionIsScopedToTheAccrualAndLeavesTheRecord(bool $available): void
    {
        $clock = new MockClock('2027-05-29 09:00:00 Europe/Moscow');
        $date = new \DateTimeImmutable('2027-05-29');
        $actor = new User('accountant@example.com');
        $accrual = new ObjectTaxAccrual(
            $this->assignment($this->type()),
            $date,
            $date,
            $date,
            $date,
            $date,
            '100.05',
            $actor,
            $clock->now(),
        );
        $payment = new ObjectTaxPayment($accrual, $date, '40.00', $actor, $clock->now());
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::once())->method('findOneBy')->with([
            'id' => 12,
            'objectTaxAccrual' => $accrual,
            'isDeleted' => false,
        ])->willReturn($available ? $payment : null);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('getRepository')->with(ObjectTaxPayment::class)->willReturn($repository);
        $em->expects(self::never())->method('remove');
        $em->expects(self::exactly((int) $available))->method('flush');

        if (!$available) {
            $this->expectException(NotFoundHttpException::class);
        }

        new ObjectTaxPaymentService($em, $clock, $this->calendar($em))->delete($accrual, 12);

        self::assertTrue($payment->isDeleted());
        self::assertSame('40.00', $payment->paymentSum);
    }

    /** @param list<Role> $roles @param list<string> $allowed */
    #[DataProvider('roles')]
    public function testPropertyExpensePermissions(array $roles, array $allowed): void
    {
        $user = new User('test@example.com');
        $user->setRoles(array_map(static fn (Role $role): string => $role->value, $roles));
        $token = new UsernamePasswordToken($user, 'api', $user->getRoles());
        $voter = new ObjectTaxVoter();

        foreach (self::expenseActions() as $action) {
            self::assertSame(
                in_array($action, $allowed, true) ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED,
                $voter->vote($token, null, [$action]),
                $action,
            );
        }
    }

    public static function roles(): iterable
    {
        yield 'administrator' => [[Role::Admin], array_diff(self::expenseActions(), [ObjectTaxVoter::VIEW_REPORT])];
        yield 'super administrator' => [[Role::SuperAdmin], self::expenseActions()];
        yield 'director' => [[Role::Director], [ObjectTaxVoter::CREATE_TYPE, ObjectTaxVoter::LINK, ObjectTaxVoter::EDIT_LINK, ObjectTaxVoter::UNLINK, ObjectTaxVoter::VIEW_REPORT]];
        yield 'accountant' => [[Role::Accountant], [ObjectTaxVoter::CREATE_TYPE, ObjectTaxVoter::LINK, ObjectTaxVoter::POST, ObjectTaxVoter::VIEW_REPORT]];
        yield 'director and accountant' => [[Role::Director, Role::Accountant], [
            ObjectTaxVoter::CREATE_TYPE, ObjectTaxVoter::LINK, ObjectTaxVoter::EDIT_LINK, ObjectTaxVoter::UNLINK, ObjectTaxVoter::POST, ObjectTaxVoter::VIEW_REPORT,
        ]];
        yield 'lawyer' => [[Role::Lawyer], []];
        yield 'technician' => [[Role::Technician], []];
        yield 'ordinary user' => [[], []];
    }

    /** @return list<string> */
    private static function expenseActions(): array
    {
        return [
            ObjectTaxVoter::CREATE_TYPE,
            ObjectTaxVoter::EDIT_TYPE,
            ObjectTaxVoter::LINK,
            ObjectTaxVoter::EDIT_LINK,
            ObjectTaxVoter::UNLINK,
            ObjectTaxVoter::POST,
            ObjectTaxVoter::DELETE_PAYMENT,
            ObjectTaxVoter::VIEW_REPORT,
        ];
    }

    public function testTwoObjectsShareCreditTermsAndKeepSeparateValidityAndCounterparties(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('wrapInTransaction')->willReturnCallback(static fn (callable $operation) => $operation($em));
        $types = new TaxService($em);
        $assignments = new ObjectTaxService($em, $types, new ContractorService($em));
        $type = $this->type();
        $type->paymentOrder = ContractPaymentOrder::Advance;
        $em->expects(self::exactly(2))->method('find')->with(Tax::class, 17)->willReturn($type);
        $em->expects(self::exactly(3))->method('persist');
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findOneBy')->willReturn(null);
        $providers = [
            101 => new Contractor('Получатель 1'),
            102 => new Contractor('Получатель 2'),
            103 => new Contractor('Новый получатель 1'),
        ];
        $providerRepository = $this->createStub(EntityRepository::class);
        $providerRepository->method('find')->willReturnCallback(static fn (int $id): Contractor => $providers[$id]);
        $em->expects(self::exactly(5))->method('getRepository')->willReturnMap([
            [ObjectTax::class, $repository],
            [Contractor::class, $providerRepository],
        ]);

        $updated = $types->save(new TaxInput(
            'Аренда земли',
            ContractPaymentPeriod::Quarter,
            ContractPaymentOrder::Credit,
            paymentDueLastDay: true,
        ), $type);
        $firstObject = new RentalObject(new LandLord('Арендодатель'), '100', 'Первый объект', 'Адрес');
        $secondObject = new RentalObject($firstObject->getLandLord(), '100', 'Второй объект', 'Адрес');
        $first = $assignments->save($firstObject, new ObjectTaxInput(true, '2027-02-12', contractorId: 101, taxId: 17));
        $second = $assignments->save($secondObject, new ObjectTaxInput(false, '2027-05-01', '2027-05-30', 102, 17));
        $assignments->save($firstObject, new ObjectTaxInput(true, '2027-03-01', '2027-04-15', 103), $first);

        self::assertSame($updated, $first->tax);
        self::assertSame($updated, $second->tax);
        self::assertSame($firstObject, $first->object);
        self::assertSame($secondObject, $second->object);
        self::assertSame($providers[103], $first->contractor);
        self::assertSame($providers[102], $second->contractor);
        self::assertTrue($first->active);
        self::assertFalse($second->active);
        self::assertSame('2027-03-01', $first->validFrom->format('Y-m-d'));
        self::assertSame('2027-04-15', $first->validUntil?->format('Y-m-d'));
        self::assertSame('2027-05-01', $second->validFrom->format('Y-m-d'));
        self::assertSame('2027-05-30', $second->validUntil?->format('Y-m-d'));
        self::assertSame(ContractPaymentOrder::Credit, $updated->paymentOrder);
        $start = new \DateTimeImmutable('2027-01-01');
        self::assertSame('2027-04-01', $first->creationDate($start)->format('Y-m-d'));
        self::assertSame('2027-04-30', $updated->suggestedDueDate($start)?->format('Y-m-d'));
    }

    public function testRelinkingReactivatesTheSameAssignment(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('wrapInTransaction')->willReturnCallback(static fn (callable $operation) => $operation($em));
        $type = $this->type();
        $assignment = $this->assignment($type);
        $em->expects(self::once())->method('find')->with(Tax::class, 17)->willReturn($type);
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::once())->method('findOneBy')->with(['object' => $assignment->object, 'tax' => $type])->willReturn($assignment);
        $provider = new Contractor('Новый получатель');
        $providerRepository = $this->createStub(EntityRepository::class);
        $providerRepository->method('find')->willReturn($provider);
        $em->expects(self::exactly(2))->method('getRepository')->willReturnMap([
            [ObjectTax::class, $repository],
            [Contractor::class, $providerRepository],
        ]);
        $em->expects(self::never())->method('persist');
        $service = new ObjectTaxService($em, new TaxService($em), new ContractorService($em));

        $service->unlink($assignment);
        self::assertTrue($assignment->isDeleted());

        $result = $service->save($assignment->object, new ObjectTaxInput(true, '2027-02-12', contractorId: 101, taxId: 17));
        self::assertSame($assignment, $result);
        self::assertFalse($result->isDeleted());
        self::assertSame($provider, $result->contractor);
    }

    private function calendar(EntityManagerInterface $em): RoleCalendarService
    {
        return new RoleCalendarService($this->createStub(Connection::class), new ServiceSettingsService($em));
    }

    private function assignment(Tax $type): ObjectTax
    {
        $assignment = new ObjectTax(
            new RentalObject(new LandLord('Арендодатель'), '100', 'Объект', 'Адрес'),
            $type,
            new Contractor('Департамент имущества'),
        );
        $assignment->active = true;
        $assignment->validFrom = new \DateTimeImmutable('2027-02-12');
        $assignment->validUntil = null;

        return $assignment;
    }

    private function type(): Tax
    {
        $type = new Tax();
        $type->name = 'Аренда земли';
        $type->period = new Period(2, 'Квартал');
        $type->paymentOrder = ContractPaymentOrder::Credit;
        $type->paymentDueDay = 31;
        $type->paymentDueLastDay = false;

        return $type;
    }
}
