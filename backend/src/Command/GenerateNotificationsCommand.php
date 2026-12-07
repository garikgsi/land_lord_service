<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\ContractNotificationService;
use App\Service\MeterCalendarService;
use App\Service\MeterNotificationService;
use App\Service\RoleCalendarService;
use App\Service\UnityProviderContractNotificationService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:notifications:generate', description: 'Создать общие события ролевых календарей по договорам и счётчикам.')]
final readonly class GenerateNotificationsCommand
{
    public function __construct(
        private ContractNotificationService $contracts,
        private MeterNotificationService $meters,
        private UnityProviderContractNotificationService $suppliers,
        private MeterCalendarService $meterCalendar,
        private RoleCalendarService $calendar,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        if (!$this->calendar->isAvailable()) {
            $io->success('Сформировано уведомлений: '.($this->contracts->generate() + $this->meters->generate() + $this->suppliers->generate()));

            return Command::SUCCESS;
        }

        $count = $this->contracts->generate(calendar: $this->calendar)
            + $this->meters->generate(calendar: $this->calendar)
            + $this->suppliers->generate(calendar: $this->calendar)
            + $this->meterCalendar->publishVerifications($this->calendar);

        $io->success('Сформировано событий календаря: '.$count);

        return Command::SUCCESS;
    }
}
