<?php

namespace App\Core\Repository;

use App\Core\Entity\Voucher;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;

class VoucherRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Voucher::class);
    }

    public function save(Voucher $voucher): void
    {
        $this->getEntityManager()->persist($voucher);
        $this->getEntityManager()->flush();
    }

    /**
     * Locks the row until the end of the transaction and reloads the entity.
     */
    public function lock(Voucher $voucher): void
    {
        $this->getEntityManager()->refresh($voucher, LockMode::PESSIMISTIC_WRITE);
    }

    public function isTransactionActive(): bool
    {
        return $this->getEntityManager()->getConnection()->isTransactionActive();
    }

    public function getVoucherByCode(string $code): ?Voucher
    {
        return $this->createQueryBuilder('v')
            ->andWhere('v.code = :code')
            ->andWhere('v.deletedAt IS NULL')
            ->setParameter('code', $code)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
