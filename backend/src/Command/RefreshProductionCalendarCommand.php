<?php

declare(strict_types=1);

namespace App\Command;

use App\Notification\ProductionCalendar;
use App\Service\ProductionCalendarService;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:notifications:refresh-calendar', description: 'Загрузить производственный календарь РФ для текущего и следующего годов.')]
final readonly class RefreshProductionCalendarCommand
{
    public function __construct(private ProductionCalendarService $calendar, private ClockInterface $clock)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        if (!$this->calendar->isAvailable()) {
            $io->warning('Хранилище производственного календаря ещё не создано.');

            return Command::FAILURE;
        }

        $currentYear = (int) $this->clock->now()->setTimezone(new \DateTimeZone(ProductionCalendar::TIMEZONE))->format('Y');
        foreach ([$currentYear, $currentYear + 1] as $year) {
            try {
                if ($this->calendar->refresh($year)) {
                    $io->writeln(sprintf('Производственный календарь за %d год проверен.', $year));
                } elseif ($currentYear === $year) {
                    $io->warning(sprintf('XMLCalendar не опубликовал данные за %d год.', $year));
                }
            } catch (\RuntimeException|\JsonException $exception) {
                $io->warning(sprintf('Календарь за %d год не обновлён. %s', $year, $exception->getMessage()));
            }
        }

        if (!$this->calendar->hasYear($currentYear)) {
            $io->error('Нет производственного календаря на текущий год. Расписания с исключением праздников ожидают загрузки.');

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
