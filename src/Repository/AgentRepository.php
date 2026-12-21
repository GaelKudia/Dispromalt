<?php

namespace App\Repository;

use App\Entity\Agent;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Agent>
 */
class AgentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Agent::class);
    }

    /**
     * @return Agent[] agents actifs, triés par nom
     */
    public function actifs(?string $modePointage = null): array
    {
        $qb = $this->createQueryBuilder('a')
            ->where('a.actif = true')
            ->orderBy('a.nom', 'ASC');

        if ($modePointage !== null) {
            $qb->andWhere('a.modePointage = :mode')->setParameter('mode', $modePointage);
        }

        return $qb->getQuery()->getResult();
    }
}
