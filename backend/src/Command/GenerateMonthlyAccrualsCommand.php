<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\ContractAccrualService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:accruals:monthly', description: 'Восполнить начисления текущего периода и проверить обеспечение действующих договоров.')]
final readonly class GenerateMonthlyAccrualsCommand
{
    public function __construct(private ContractAccrualService $accruals)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $io->success('Создано или пересчитано начислений: '.$this->accruals->postMonthlyAccruals());

        return Command::SUCCESS;
    }
}
