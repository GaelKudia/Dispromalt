<?php

namespace App\Repository;

use App\Entity\Agent;
use App\Entity\ModificationPointage;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ModificationPointage>
 */
class ModificationPointageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ModificationPointage::class);
    }

    /**
     * Corrections d'un agent sur une période, de la plus récente à la plus ancienne.
     *
     * @return ModificationPointage[]
     */
    public function pourAgentEtPeriode(Agent $agent, \DateTimeImmutable $debut, \DateTimeImmutable $fin): array
    {
        return $this->createQueryBuilder('m')
            ->where('m.agent = :agent')
            ->andWhere('m.jour BETWEEN :debut AND :fin')
            ->setParameter('agent', $agent)
            ->setParameter('debut', $debut->setTime(0, 0), 'date_immutable')
            ->setParameter('fin', $fin->setTime(0, 0), 'date_immutable')
            ->orderBy('m.le', 'DESC')
            ->addOrderBy('m.id', 'DESC')
            ->getQuery()
            ->getResult();
    }
}
