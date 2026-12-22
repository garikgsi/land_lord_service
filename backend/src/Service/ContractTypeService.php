<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\ContractTypeInput;
use App\Dto\RegistryListQuery;
use App\Entity\ContractType;
use App\Entity\User;
use App\Security\Role;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

final readonly class ContractTypeService
{
    public function __construct(
        private EntityManagerInterface $em,
        private RoleHierarchyInterface $roleHierarchy,
    ) {
    }

    public function find(int $id): ?ContractType
    {
        return $this->em->getRepository(ContractType::class)->find($id);
    }

    public function present(ContractType $record, bool $includeAreaLock = false): array
    {
        return [
            ...($record->isDeleted() ? ['isDeleted' => true] : []),
            'id' => $record->getId(),
            'name' => $record->getName(),
            'usesArea' => $record->usesArea(),
            ...($includeAreaLock ? ['areaLocked' => $this->hasContracts($record)] : []),
        ];
    }

    public function list(RegistryListQuery $input): array
    {
        $query = $this->em->getRepository(ContractType::class)->createQueryBuilder('r', showDeleted: $input->showDeleted);
        if ('' !== trim($input->query)) {
            $query->andWhere('LOWER(r.name) LIKE :query')->setParameter('query', '%'.mb_strtolower(trim($input->query)).'%');
        }
        ListSort::apply($query, $input->sort, ['name' => 'LOWER(r.name)']);
        $items = array_map($this->present(...), $query->addOrderBy('r.id', 'ASC')->getQuery()->getResult());

        return ['items' => $items, 'total' => count($items), 'page' => 1, 'pageSize' => count($items)];
    }

    public function save(ContractTypeInput $input, User $actor, ?ContractType $record = null): ContractType
    {
        return $this->em->wrapInTransaction(function () use ($input, $actor, $record): ContractType {
            if (null !== $record) {
                $this->em->refresh($record, LockMode::PESSIMISTIC_WRITE);
                if ($record->isDeleted()) {
                    throw new ConflictHttpException('Сначала восстановите тип договора.');
                }
            }
            $record ??= new ContractType(trim($input->name));
            if (null !== $input->usesArea && $input->usesArea !== $record->usesArea()) {
                $roles = $this->roleHierarchy->getReachableRoleNames($actor->getRoles());
                if (!in_array(Role::Lawyer->value, $roles, true)) {
                    throw new AccessDeniedException('Менять признак «Указывать площадь» может юрист или суперадминистратор.');
                }
                if ($this->hasContracts($record)) {
                    throw new ConflictHttpException('Для этого типа уже созданы договоры. Менять признак «Указывать площадь» нельзя.');
                }
                $record->setUsesArea($input->usesArea);
            }
            $record->setName(trim($input->name));
            $this->em->persist($record);

            return $record;
        });
    }

    private function hasContracts(ContractType $record): bool
    {
        return null !== $record->getId() && (bool) $this->em->getConnection()->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM contracts WHERE contract_type_id = ? UNION ALL SELECT 1 FROM contracts_history WHERE contract_type_id = ?)',
            [$record->getId(), $record->getId()],
        );
    }

    public function remove(ContractType $record): void
    {
        $this->em->wrapInTransaction(function () use ($record): void {
            $this->em->refresh($record, LockMode::PESSIMISTIC_WRITE);
            if (1 === $record->getId()) {
                throw new ConflictHttpException('Тип «аренда» используется по умолчанию и не удаляется.');
            }
            SoftDeletionGuard::assertUnused($this->em, $record);
            $record->markDeleted();
            $this->em->flush();
        });
    }
}
