<?php

namespace App\Repository;

use App\Entity\JourCalendrier;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<JourCalendrier>
 */
class JourCalendrierRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, JourCalendrier::class);
    }

    /**
     * Exceptions du calendrier entre deux dates incluses, indexées par « Y-m-d ».
     *
     * @return array<string, JourCalendrier>
     */
    public function entre(\DateTimeImmutable $debut, \DateTimeImmutable $fin): array
    {
        $jours = $this->createQueryBuilder('j')
            ->where('j.jour BETWEEN :debut AND :fin')
            ->setParameter('debut', $debut->setTime(0, 0), 'date_immutable')
            ->setParameter('fin', $fin->setTime(0, 0), 'date_immutable')
            ->orderBy('j.jour', 'ASC')
            ->getQuery()
            ->getResult();

        $index = [];
        foreach ($jours as $j) {
            $index[$j->getJour()->format('Y-m-d')] = $j;
        }

        return $index;
    }
}
