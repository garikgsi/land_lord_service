<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Meter;
use App\Entity\UnityProviderContract;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final readonly class UnityProviderContractMeterService
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function release(Meter $meter): void
    {
        $contracts = $this->em->getRepository(UnityProviderContract::class)->createQueryBuilder('c')
            ->andWhere(':meter MEMBER OF c.meters')->setParameter('meter', $meter)
            ->orderBy('c.id', 'ASC')->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->getResult();
        foreach ($contracts as $contract) {
            $contract->removeMeter($meter);
        }
    }
}
