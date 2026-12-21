<?php

namespace App\Repository;

use App\Entity\Agent;
use App\Entity\CodeActivation;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CodeActivation>
 */
class CodeActivationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CodeActivation::class);
    }

    public function pourEmpreinte(string $empreinte): ?CodeActivation
    {
        return $this->findOneBy(['empreinteCode' => $empreinte]);
    }

    /** @return CodeActivation[] codes ni utilisés ni annulés de l'agent */
    public function enAttentePourAgent(Agent $agent): array
    {
        return $this->findBy(['agent' => $agent, 'utiliseLe' => null, 'annule' => false]);
    }
}
