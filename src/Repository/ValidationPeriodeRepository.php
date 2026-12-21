<?php

namespace App\Repository;

use App\Entity\ValidationPeriode;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ValidationPeriode>
 */
class ValidationPeriodeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ValidationPeriode::class);
    }

    public function pour(int $mois, int $annee): ?ValidationPeriode
    {
        return $this->findOneBy(['mois' => $mois, 'annee' => $annee]);
    }

    /** @return ValidationPeriode[] périodes en attente du coordonnateur */
    public function soumises(): array
    {
        return $this->findBy(['statut' => ValidationPeriode::SOUMISE], ['annee' => 'ASC', 'mois' => 'ASC']);
    }
}
