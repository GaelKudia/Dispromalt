<?php

namespace App\Repository;

use App\Entity\Agent;
use App\Entity\Pointage;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Pointage>
 */
class PointageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Pointage::class);
    }

    public function pourAgentEtJour(Agent $agent, \DateTimeImmutable $jour): ?Pointage
    {
        return $this->findOneBy(['agent' => $agent, 'jour' => $jour->setTime(0, 0)]);
    }

    /**
     * Pointages d'une période, indexés par « idAgent|Y-m-d » (même clé que la grille).
     *
     * @return array<string, Pointage>
     */
    public function pourPeriode(\DateTimeImmutable $debut, \DateTimeImmutable $fin): array
    {
        $pointages = $this->createQueryBuilder('p')
            ->addSelect('a')
            ->join('p.agent', 'a')
            ->where('p.jour BETWEEN :debut AND :fin')
            ->setParameter('debut', $debut->setTime(0, 0), 'date_immutable')
            ->setParameter('fin', $fin->setTime(0, 0), 'date_immutable')
            ->getQuery()
            ->getResult();

        $index = [];
        foreach ($pointages as $p) {
            $index[$p->getAgent()->getId() . '|' . $p->getJour()->format('Y-m-d')] = $p;
        }

        return $index;
    }
}
