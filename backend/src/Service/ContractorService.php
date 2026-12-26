<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\RegistryListQuery;
use App\Dto\ContractorInput;
use App\Entity\Contractor;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ContractorService
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function find(int $id): ?Contractor
    {
        return $this->em->getRepository(Contractor::class)->find($id);
    }

    public function present(Contractor $record): array
    {
        return [...($record->isDeleted() ? ['isDeleted' => true] : []), 'id' => $record->getId(), 'name' => $record->getName()];
    }

    public function list(RegistryListQuery $input): array
    {
        $query = $this->em->getRepository(Contractor::class)->createQueryBuilder('p', showDeleted: $input->showDeleted);

        if ('' !== trim($input->query)) {
            $query->andWhere('LOWER(p.name) LIKE :query')->setParameter('query', '%'.mb_strtolower(trim($input->query)).'%');
        }

        ListSort::apply($query, $input->sort, ['name' => 'LOWER(p.name)']);
        $items = array_map($this->present(...), $query->addOrderBy('p.name', 'ASC')->addOrderBy('p.id', 'ASC')->getQuery()->getResult());

        return ['items' => $items, 'total' => count($items), 'page' => 1, 'pageSize' => count($items)];
    }

    public function save(ContractorInput $input, ?Contractor $record = null): Contractor
    {
        $record ??= new Contractor(trim($input->name));
        $record->setName(trim($input->name));
        $this->em->persist($record);
        $this->em->flush();

        return $record;
    }

    public function remove(Contractor $record): void
    {
        $this->em->wrapInTransaction(function () use ($record): void {
            $this->em->refresh($record, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            SoftDeletionGuard::assertUnused($this->em, $record);
            $record->markDeleted();
            $this->em->flush();
        });
    }
}
