<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Dto\MeterVerificationInput;
use App\Entity\Meter;
use App\Entity\Unity;
use App\Service\MeterVerificationService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

final class MeterDeadlineTest extends TestCase
{
    public function testUsesExplicitDeadlineAndRequiresBothVerificationDates(): void
    {
        $due = new \DateTimeImmutable('2031-07-06');
        $meter = new Meter(new Unity('Вода', true), new \DateTimeImmutable('2020-01-01'), 0, $due);
        $service = new MeterVerificationService($this->createStub(EntityManagerInterface::class));
        self::assertSame(['nextVerificationDate' => '2031-07-06', 'verificationExpired' => false], $service->state($meter, $due));
        self::assertTrue($service->state($meter, $due->modify('+1 day'))['verificationExpired']);
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        self::assertCount(2, $validator->validate(new MeterVerificationInput()));
    }
}
