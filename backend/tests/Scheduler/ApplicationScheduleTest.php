<?php

declare(strict_types=1);

namespace App\Tests\Scheduler;

use App\Scheduler\ApplicationSchedule;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Messenger\RunCommandContext;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Scheduler\Event\FailureEvent;
use Symfony\Component\Scheduler\Event\PostRunEvent;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Component\Scheduler\Generator\MessageGenerator;

final class ApplicationScheduleTest extends TestCase
{
    public function testTheSchedulerRetriesBeforeSkippingTheCompletedMoscowMonth(): void
    {
        $clock = new MockClock('2026-12-31 20:57:58 UTC');
        $events = new EventDispatcher();
        $schedule = new ApplicationSchedule($events, $clock);
        $generator = new MessageGenerator($schedule, 'default', $clock);
        $tick = static function (bool $failMonthlyAccruals = false) use ($events, $schedule, $generator): array {
            $commands = [];
            foreach ($generator->getMessages() as $context => $message) {
                self::assertInstanceOf(RunCommandMessage::class, $message);
                $event = $events->dispatch(new PreRunEvent($schedule, $context, $message));
                if ($event->shouldCancel()) {
                    continue;
                }

                $command = explode(' ', $message->input, 2)[0];
                $commands[] = $command;
                if ($failMonthlyAccruals && 'app:accruals:monthly' === $command) {
                    $events->dispatch(new FailureEvent($schedule, $context, $message, new \RuntimeException('Temporary failure')));
                    continue;
                }
                $events->dispatch(new PostRunEvent($schedule, $context, $message, new RunCommandContext($message, Command::SUCCESS, '')));
            }

            return $commands;
        };

        $notifications = ['app:notifications:generate', 'app:notifications:deliver'];
        $all = ['app:accruals:monthly', ...$notifications];
        self::assertSame([], $tick());

        $clock->sleep(1);
        self::assertSame(['app:notifications:refresh-calendar', ...$all], $tick(failMonthlyAccruals: true));

        $clock->sleep(60);
        self::assertSame($all, $tick());

        $clock->sleep(60);
        self::assertSame($notifications, $tick());

        $clock->sleep(60);
        self::assertSame($all, $tick());

        $clock->sleep(60 * 24);
        self::assertSame($notifications, $tick());
    }
}
