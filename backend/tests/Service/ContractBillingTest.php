<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Dto\ContractAmendmentInput;
use App\Dto\ContractInput;
use App\Dto\TaxInput;
use App\Dto\UtilityPaymentSettings;
use App\Entity\ContractPaymentOrder;
use App\Entity\ContractPaymentPeriod;
use App\Entity\ContractPaymentTerms;
use App\Service\ContractAccrualService;
use App\Service\ContractPaymentService;
use App\Service\EntityHistoryService;
use App\Service\ServiceSettingsService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Validator\Validation;

final class ContractBillingTest extends TestCase
{
    public function testPaymentDayInputRange(): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        foreach ([null, 0, 1, 28, 29, 30, 31] as $day) {
            $inputs = [
                new ContractInput(paymentDueDay: $day),
                new ContractAmendmentInput(paymentDueDay: $day),
                new TaxInput('Налог', ContractPaymentPeriod::Month, ContractPaymentOrder::Advance, $day),
                new UtilityPaymentSettings(ContractPaymentOrder::Credit, $day),
            ];
            foreach ($inputs as $input) {
                $errors = $validator->validateProperty($input, 'paymentDueDay');
                self::assertCount(in_array($day, [null, 1, 28], true) ? 0 : 1, $errors, $input::class.' day '.$day);
            }
        }
    }

    #[DataProvider('dueDates')]
    public function testDueDate(
        ContractPaymentPeriod $period,
        ContractPaymentOrder $order,
        ?int $day,
        string $month,
        string $start,
        string $end,
        ?string $signedAt,
        string $due,
    ): void {
        $terms = new ContractPaymentTerms($order, $period, $day);
        $date = $terms->dueDate(
            $period->start(new \DateTimeImmutable($month)),
            new \DateTimeImmutable($start),
            new \DateTimeImmutable($end),
            null === $signedAt ? null : new \DateTimeImmutable($signedAt),
        );

        self::assertSame($due, $date->format('Y-m-d'));
    }

    public static function dueDates(): iterable
    {
        $advance = ContractPaymentOrder::Advance;
        $credit = ContractPaymentOrder::Credit;
        $month = ContractPaymentPeriod::Month;
        $quarter = ContractPaymentPeriod::Quarter;
        $year = ContractPaymentPeriod::Year;
        yield 'monthly advance' => [$month, $advance, 5, '2026-11-20', '2026-01-01', '2026-12-31', null, '2026-11-05'];
        yield 'monthly credit' => [$month, $credit, 5, '2026-11-20', '2026-01-01', '2026-12-31', null, '2026-12-05'];
        yield 'custom day' => [$month, $advance, 25, '2026-11-20', '2026-01-01', '2026-12-31', null, '2026-11-25'];
        yield 'quarterly advance' => [$quarter, $advance, 5, '2026-11-20', '2026-01-01', '2026-12-31', null, '2026-10-05'];
        yield 'quarterly credit' => [$quarter, $credit, 5, '2026-11-20', '2026-01-01', '2026-12-31', null, '2027-01-05'];
        yield 'annual advance' => [$year, $advance, 5, '2026-11-20', '2026-01-01', '2026-12-31', null, '2026-01-05'];
        yield 'annual credit' => [$year, $credit, 5, '2026-11-20', '2026-01-01', '2026-12-31', null, '2027-01-05'];
        yield 'end of leap February' => [$month, $credit, null, '2028-01-22', '2027-01-01', '2028-12-31', null, '2028-02-29'];
        yield 'numeric day in a short month' => [$month, $advance, 31, '2027-02-10', '2027-01-01', '2027-12-31', null, '2027-02-28'];
        yield 'signed after the first deadline' => [$quarter, $advance, 5, '2026-11-20', '2026-11-20', '2026-12-31', '2026-11-22', '2026-11-27'];
        yield 'lease ends before the period closes' => [$quarter, $credit, 5, '2026-11-20', '2026-01-01', '2026-11-20', null, '2026-11-25'];
    }

    public function testQuarterUsesPeriodPriceAndSplitHoliday(): void
    {
        $em = $this->createStub(EntityManagerInterface::class);
        $clock = new MockClock('2027-02-20 12:00:00 Europe/Moscow');
        $events = new EventDispatcher();
        $service = new ContractAccrualService($em, $clock, new ContractPaymentService($em, $clock, $events), new EntityHistoryService($em), $events, new ServiceSettingsService($em));
        $plan = $service->plan(
            new \DateTimeImmutable('2027-01-01'),
            new \DateTimeImmutable('2027-06-30'),
            '90000',
            new \DateTimeImmutable('2027-01-31'),
            terms: new ContractPaymentTerms(period: ContractPaymentPeriod::Quarter),
        );

        self::assertSame(2, $plan['monthCount']);
        self::assertSame('90000.00', $plan['totalAmount']);
        self::assertSame(['2027-01-01', '2027-01-01'], array_column($plan['periods'], 'periodMonth'));
        self::assertSame(['2027-01-01', '2027-02-01'], array_column($plan['periods'], 'periodStart'));
        self::assertSame(['2027-01-31', '2027-03-31'], array_column($plan['periods'], 'periodEnd'));
        self::assertSame(['31000.00', '59000.00'], array_column($plan['periods'], 'amount'));
        self::assertSame([true, false], array_column($plan['periods'], 'isHoliday'));
    }
}
