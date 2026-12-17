<?php

namespace App\Repository;

use App\Entity\Agent;
use App\Entity\AppareilPointage;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AppareilPointage>
 */
class AppareilPointageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AppareilPointage::class);
    }

    public function actifPourEmpreinte(string $empreinte): ?AppareilPointage
    {
        return $this->findOneBy(['empreinteJeton' => $empreinte, 'revoqueLe' => null]);
    }

    /** @return AppareilPointage[] */
    public function actifsPourAgent(Agent $agent): array
    {
        return $this->findBy(['agent' => $agent, 'revoqueLe' => null]);
    }

    /**
     * Téléphone actif de chaque agent, indexé par id d'agent.
     *
     * @return array<int, AppareilPointage>
     */
    public function actifsParAgent(): array
    {
        $index = [];
        foreach ($this->findBy(['revoqueLe' => null]) as $a) {
            $index[$a->getAgent()->getId()] = $a;
        }

        return $index;
    }
}
