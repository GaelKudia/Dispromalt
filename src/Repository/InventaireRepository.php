<?php

namespace App\Repository;

use App\Entity\Inventaire;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Inventaire>
 */
class InventaireRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Inventaire::class);
    }

    /** L'inventaire en cours de comptage (il ne peut y en avoir qu'un). */
    public function findEnCours(): ?Inventaire
    {
        return $this->findOneBy(['statut' => Inventaire::STATUT_BROUILLON], ['id' => 'DESC']);
    }

    /** Le dernier inventaire d'ouverture validé : il définit le stock initial et le point de départ du journal. */
    public function findDerniereOuverture(): ?Inventaire
    {
        return $this->createQueryBuilder('i')
            ->where('i.type = :type')
            ->andWhere('i.statut = :statut')
            ->setParameter('type', Inventaire::TYPE_OUVERTURE)
            ->setParameter('statut', Inventaire::STATUT_VALIDE)
            ->orderBy('i.dateValidation', 'DESC')
            ->addOrderBy('i.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** @return Inventaire[] */
    public function findAllRecents(): array
    {
        return $this->createQueryBuilder('i')
            ->leftJoin('i.creePar', 'c')->addSelect('c')
            ->leftJoin('i.validePar', 'v')->addSelect('v')
            ->orderBy('i.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /** Prochain numéro : INV-AAAA-NNN. */
    public function prochainNumero(\DateTimeInterface $date): string
    {
        $prefixe = 'INV-' . $date->format('Y') . '-';
        $dernier = $this->createQueryBuilder('i')
            ->select('i.numero')
            ->where('i.numero LIKE :p')
            ->setParameter('p', $prefixe . '%')
            ->orderBy('i.numero', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        $n = $dernier ? ((int) substr($dernier['numero'], strlen($prefixe))) + 1 : 1;
        return $prefixe . str_pad((string) $n, 3, '0', STR_PAD_LEFT);
    }
}
