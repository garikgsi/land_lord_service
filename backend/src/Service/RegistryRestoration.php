<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Contract;
use App\Entity\Meter;
use App\Entity\ObjectMeter;
use App\Entity\RentalObject;
use App\Entity\Renter;
use App\Entity\SpaceMeter;
use App\Entity\UnityProviderContract;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class RegistryRestoration
{
    public function __construct(private EntityManagerInterface $em, private ContractService $contracts)
    {
    }

    /** The controller supplies the entity class, never the request. */
    public function restore(string $class, int $id): void
    {
        try {
            $this->em->wrapInTransaction(function () use ($class, $id): void {
                $record = $this->em->find($class, $id);
                if (null === $record) {
                    throw new NotFoundHttpException('Запись не найдена.');
                }
                if ($record instanceof Contract) {
                    $this->contracts->restore($record);

                    return;
                }
                $this->em->refresh($record, LockMode::PESSIMISTIC_WRITE);
                if (!$record->isDeleted()) {
                    return;
                }
                $parents = match (true) {
                    $record instanceof RentalObject => [$record->getLandLord()],
                    $record instanceof Renter => [$record->getOwnership()],
                    $record instanceof UnityProviderContract => [$record->getObject(), $record->getUnityProvider(), ...$record->getUnities(), ...$record->getMeters()],
                    $record instanceof Meter => [
                        $record->getUtility(),
                        $this->em->getRepository(SpaceMeter::class)->findOneBy(['meter' => $record])?->getSpace(),
                        $this->em->getRepository(ObjectMeter::class)->findOneBy(['meter' => $record])?->getObject(),
                    ],
                    default => [],
                };
                SoftDeletionGuard::assertActive($this->em, ...array_filter($parents));

                if ($record instanceof UnityProviderContract) {
                    if (null !== $record->getMergedInto()) {
                        throw new ConflictHttpException('Договор объединён с договором № '.$record->getMergedInto()->getId().'.');
                    }
                    foreach ($record->getMeters() as $meter) {
                        $installation = $this->em->getRepository(ObjectMeter::class)->findOneBy(['meter' => $meter]);
                        $occupied = $this->em->getRepository(UnityProviderContract::class)->createQueryBuilder('c')
                            ->select('COUNT(c.id)')->andWhere(':meter MEMBER OF c.meters')->setParameter('meter', $meter)
                            ->getQuery()->getSingleScalarResult();
                        if ($installation?->getObjectUnityProvider()?->getUnityProvider() !== $record->getUnityProvider()
                            || $installation?->getObject() !== $record->getObject()
                            || !$record->getUnities()->contains($meter->getUtility())
                            || $occupied > 0) {
                            throw new ConflictHttpException('Привязка счётчика изменилась. Проверьте место установки и действующие договоры поставщика.');
                        }
                    }
                }
                $record->restore();
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw new ConflictHttpException('Запись с такими реквизитами уже существует.', $exception);
        }
    }
}
