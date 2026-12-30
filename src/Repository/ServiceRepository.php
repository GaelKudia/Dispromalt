<?php

namespace App\Repository;

use App\Entity\Service;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Service>
 */
class ServiceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Service::class);
    }

    /**
     * Ateliers où le coordonnateur peut envoyer une fiche à imprimer : les services de l'étape
     * « impression » qui n'ont pas de sous-service (Numérique, qui a Digital 1 et 2, n'en est pas un).
     *
     * @return list<Service>
     */
    public function ateliersImpression(): array
    {
        return $this->createQueryBuilder('s')
            ->where('s.fonctionBat = :fonction')
            ->andWhere('NOT EXISTS (SELECT 1 FROM ' . Service::class . ' c WHERE c.parent = s)')
            ->setParameter('fonction', Service::BAT_IMPRESSION)
            ->orderBy('s.nom', 'ASC')
            ->getQuery()->getResult();
    }

//    /**
//     * @return Service[] Returns an array of Service objects
//     */
//    public function findByExampleField($value): array
//    {
//        return $this->createQueryBuilder('s')
//            ->andWhere('s.exampleField = :val')
//            ->setParameter('val', $value)
//            ->orderBy('s.id', 'ASC')
//            ->setMaxResults(10)
//            ->getQuery()
//            ->getResult()
//        ;
//    }

//    public function findOneBySomeField($value): ?Service
//    {
//        return $this->createQueryBuilder('s')
//            ->andWhere('s.exampleField = :val')
//            ->setParameter('val', $value)
//            ->getQuery()
//            ->getOneOrNullResult()
//        ;
//    }
}
