<?php

namespace App\Repository;

use App\Entity\Devis;
use App\Entity\Service;
use App\Entity\SuiviDevis;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Devis>
 */
class DevisRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Devis::class);
    }

    /**
     * Devis qui attendent une validation à l'étape donnée, les plus anciens d'abord.
     * Volontairement sans filtre de date : un devis non traité ne doit jamais disparaître.
     *
     * @return Devis[]
     */
    public function enAttente(string $statut, ?Service $service = null): array
    {
        $qb = $this->createQueryBuilder('d')
            ->leftJoin('d.user', 'u')->addSelect('u')
            ->where('d.statut = :statut')
            ->setParameter('statut', $statut)
            ->orderBy('d.createdAt', 'ASC')
            ->addOrderBy('d.id', 'ASC');

        if ($service !== null) {
            $qb->andWhere('u.service = :service')->setParameter('service', $service);
        }

        return $this->avecSuivis($qb->getQuery()->getResult());
    }

    /**
     * Derniers devis émis par un agent.
     *
     * @return Devis[]
     */
    public function emisPar(User $user, int $max = 100): array
    {
        return $this->avecSuivis($this->createQueryBuilder('d')
            ->where('d.user = :user OR d.createdBy = :identifiant')
            ->setParameter('user', $user)
            ->setParameter('identifiant', $user->getUserIdentifier())
            ->orderBy('d.id', 'DESC')
            ->setMaxResults($max)
            ->getQuery()
            ->getResult());
    }

    /**
     * Bons envoyés à la caisse, quel que soit leur état : en attente d'abord, puis payés ou rejetés.
     * Les devis payés par un caissier avant la mise en place du suivi sont repris aussi.
     *
     * @return Devis[]
     */
    public function bonsDeCaisse(): array
    {
        return $this->avecSuivis($this->createQueryBuilder('d')
            ->leftJoin('d.user', 'u')->addSelect('u')
            ->leftJoin('d.decaissePar', 'dp')->addSelect('dp')
            ->addSelect('CASE WHEN d.statut = :attente THEN 0 ELSE 1 END AS HIDDEN ordre')
            ->where('d.statut = :attente')
            ->orWhere('EXISTS (SELECT sc.id FROM ' . SuiviDevis::class . ' sc WHERE sc.devis = d AND sc.statut = :attente)')
            ->orWhere('d.statut = :decaisse AND dp.roles LIKE :caissier')
            ->setParameter('attente', Devis::STATUT_ATTENTE_CAISSE)
            ->setParameter('decaisse', Devis::STATUT_DECAISSE)
            ->setParameter('caissier', '%ROLE_CAISSIER%')
            ->orderBy('ordre', 'ASC')
            ->addOrderBy('d.id', 'DESC')
            ->getQuery()
            ->getResult());
    }

    /**
     * Charge en une seule requête le suivi des devis affichés (sinon : une requête par ligne).
     *
     * @param Devis[] $devis
     *
     * @return Devis[]
     */
    public function avecSuivis(array $devis): array
    {
        if ($devis !== []) {
            $this->createQueryBuilder('d')
                ->leftJoin('d.suivis', 's')->addSelect('s')
                ->where('d IN (:devis)')
                ->setParameter('devis', $devis)
                ->orderBy('s.id', 'ASC')
                ->getQuery()
                ->getResult();
        }

        return $devis;
    }
}
