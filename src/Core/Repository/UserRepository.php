<?php

namespace App\Core\Repository;

use App\Core\Contract\UserInterface;
use App\Core\Entity\User;
use DateTime;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use RuntimeException;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use Throwable;

class UserRepository extends ServiceEntityRepository implements PasswordUpgraderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof UserInterface) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', $user::class));
        }

        $user->setPassword($newHashedPassword);
        $this->save($user);
    }

    public function save(UserInterface $user): void
    {
        $this->getEntityManager()->persist($user);
        $this->getEntityManager()->flush();
    }

    public function getUsersRegisteredAfterCount(DateTime $date): int
    {
        return $this->createQueryBuilder('u')
            ->select('COUNT(u.id)')
            ->where('u.createdAt > :date')
            ->setParameter('date', $date)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function getLastRegisteredUsers(int $limit): array
    {
        return $this->createQueryBuilder('u')
            ->where('u.deletedAt IS NULL')
            ->orderBy('u.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function findAllNotDeleted(): array
    {
        return $this->createQueryBuilder('u')
            ->where('u.deletedAt IS NULL')
            ->getQuery()
            ->getResult();
    }

    public function findByEmailIncludingDeleted(string $email): ?User
    {
        return $this->createQueryBuilder('u')
            ->where('u.email = :email')
            ->setParameter('email', $email)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findDeletedByEmail(string $email): ?User
    {
        return $this->createQueryBuilder('u')
            ->where('u.email = :email')
            ->andWhere('u.deletedAt IS NOT NULL')
            ->setParameter('email', $email)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findBy(array $criteria, ?array $orderBy = null, $limit = null, $offset = null): array
    {
        $criteria['deletedAt'] = null;
        return parent::findBy($criteria, $orderBy, $limit, $offset);
    }

    public function findAll(): array
    {
        return $this->findAllNotDeleted();
    }

    public function findOneBy(array $criteria, ?array $orderBy = null): ?User
    {
        $criteria['deletedAt'] = null;
        return parent::findOneBy($criteria, $orderBy);
    }

    public function findOneByIdWithLock(int $id): ?User
    {
        return $this->createQueryBuilder('u')
            ->where('u.id = :id')
            ->andWhere('u.deletedAt IS NULL')
            ->setParameter('id', $id)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            // The user is usually already managed; without a refresh Doctrine would return its stale balance
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    /**
     * Runs the operation in a transaction on a freshly read, row-locked user.
     * An exception rolls the transaction back but, unlike wrapInTransaction(), keeps the entity manager open.
     *
     * @template T
     * @param callable(User): T $operation
     * @return T
     */
    public function withLockedUser(int $id, callable $operation): mixed
    {
        $entityManager = $this->getEntityManager();
        $entityManager->beginTransaction();

        try {
            // Includes soft-deleted accounts, their servers and payments are still processed
            $user = $entityManager->find(User::class, $id, LockMode::PESSIMISTIC_WRITE)
                ?? throw new RuntimeException(sprintf('User %d not found.', $id));

            $result = $operation($user);

            $entityManager->flush();
            $entityManager->commit();

            return $result;
        } catch (Throwable $exception) {
            $entityManager->rollback();

            if (isset($user) && $entityManager->isOpen()) {
                $entityManager->refresh($user);
            }

            throw $exception;
        }
    }
}
