<?php

declare(strict_types=1);

namespace App\Scheduler;

use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Messenger\RunCommandContext;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\Event\PostRunEvent;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[AsSchedule('default')]
final class ApplicationSchedule implements ScheduleProviderInterface
{
    private const MONTHLY_ACCRUALS = 'app:accruals:monthly --no-interaction --no-ansi';

    private ?Schedule $schedule = null;
    private ?string $checkingDay = null;
    private ?string $completedDay = null;

    public function __construct(
        private readonly EventDispatcherInterface $events,
        private readonly ClockInterface $clock,
    ) {
    }

    public function getSchedule(): Schedule
    {
        $firstRun = $this->clock->now()->modify('+1 second');

        return $this->schedule ??= (new Schedule($this->events))
            ->with(
                RecurringMessage::every('6 hours', new RunCommandMessage('app:notifications:refresh-calendar --no-interaction --no-ansi'), $firstRun),
                RecurringMessage::every('1 minute', new RunCommandMessage(self::MONTHLY_ACCRUALS), $firstRun),
                RecurringMessage::every('1 minute', new RunCommandMessage('app:notifications:generate --no-interaction --no-ansi'), $firstRun),
                RecurringMessage::every('1 minute', new RunCommandMessage('app:notifications:deliver --no-interaction --no-ansi'), $firstRun),
            )
            ->processOnlyLastMissedRun(true)
            ->before($this->skipCompletedDay(...))
            ->after($this->recordResult(...));
    }

    private function skipCompletedDay(PreRunEvent $event): void
    {
        $message = $event->getMessage();
        if (!$message instanceof RunCommandMessage || self::MONTHLY_ACCRUALS !== $message->input) {
            return;
        }

        $this->checkingDay = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Moscow'))->format('Y-m-d');
        if ($this->completedDay === $this->checkingDay) {
            $event->shouldCancel(true);
        }
    }

    private function recordResult(PostRunEvent $event): void
    {
        $result = $event->getResult();
        if (!$result instanceof RunCommandContext) {
            return;
        }

        // Failed commands throw, so the next Scheduler tick can retry the day.
        if (self::MONTHLY_ACCRUALS === $result->message->input) {
            $this->completedDay = $this->checkingDay;
        }

        fwrite(\STDOUT, $result->output);
    }
}
