<?php

namespace App\Repository;

use App\Entity\MouvementCaisse;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class MouvementCaisseRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MouvementCaisse::class);
    }

    /** Solde de la caisse, le même pour tous ; l'argent de la comptabilité (hors caisse) n'y entre pas. */
    public function getSolde(string $devise): float
    {
        $totaux = $this->getTotaux($devise);

        return $totaux['entrees'] - $totaux['sorties'];
    }

    /**
     * Entrées et sorties de la caisse dans une devise, sans l'argent de la comptabilité (hors caisse).
     * $depuis et $jusqua compris, $avant exclu ; sans date : depuis toujours.
     *
     * @return array{entrees: float, sorties: float}
     */
    public function getTotaux(
        string $devise,
        ?\DateTimeInterface $depuis = null,
        ?\DateTimeInterface $jusqua = null,
        ?\DateTimeInterface $avant = null
    ): array {
        $qb = $this->createQueryBuilder('m')
            ->select('
                COALESCE(SUM(CASE WHEN m.type = :e THEN m.montant ELSE 0 END), 0) AS entrees,
                COALESCE(SUM(CASE WHEN m.type = :s THEN m.montant ELSE 0 END), 0) AS sorties
            ')
            ->where('m.devise = :devise')
            ->andWhere('m.horsCaisse = false')
            ->setParameter('e', MouvementCaisse::TYPE_ENTREE)
            ->setParameter('s', MouvementCaisse::TYPE_SORTIE)
            ->setParameter('devise', $devise);

        foreach (['>=' => $depuis, '<=' => $jusqua, '<' => $avant] as $operateur => $date) {
            if ($date !== null) {
                $nom = ['>=' => 'depuis', '<=' => 'jusqua', '<' => 'avant'][$operateur];
                $qb->andWhere("m.dateMouvement $operateur :$nom")->setParameter($nom, $date->format('Y-m-d'));
            }
        }
        $res = $qb->getQuery()->getSingleResult();

        return ['entrees' => (float) $res['entrees'], 'sorties' => (float) $res['sorties']];
    }

    public function peutDecaisser(string $devise, float $montant): bool
    {
        return round($this->getSolde($devise), 2) >= round($montant, 2);
    }

    /** Tous les mouvements de la caisse, les plus récents d'abord (sans les mouvements hors caisse). */
    public function findAllOrdered(): array
    {
        return $this->createQueryBuilder('m')
            ->leftJoin('m.devis', 'd')->addSelect('d')
            ->leftJoin('m.effectuePar', 'u')->addSelect('u')
            ->where('m.horsCaisse = false')
            ->orderBy('m.dateMouvement', 'DESC')
            ->addOrderBy('m.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function findByPeriode(\DateTimeInterface $debut, \DateTimeInterface $fin): array
    {
        return $this->createQueryBuilder('m')
            ->leftJoin('m.effectuePar', 'u')->addSelect('u')
            ->where('m.dateMouvement BETWEEN :d AND :f')
            ->setParameter('d', $debut)
            ->setParameter('f', $fin)
            ->orderBy('m.dateMouvement', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function getTotauxPeriode(\DateTimeInterface $debut, \DateTimeInterface $fin): array
    {
        $rows = $this->createQueryBuilder('m')
            ->select('
                m.devise,
                COALESCE(SUM(CASE WHEN m.type = :e THEN m.montant ELSE 0 END), 0) AS entrees,
                COALESCE(SUM(CASE WHEN m.type = :s THEN m.montant ELSE 0 END), 0) AS sorties
            ')
            ->where('m.dateMouvement BETWEEN :d AND :f')
            ->setParameter('e', MouvementCaisse::TYPE_ENTREE)
            ->setParameter('s', MouvementCaisse::TYPE_SORTIE)
            ->setParameter('d', $debut)
            ->setParameter('f', $fin)
            ->groupBy('m.devise')
            ->getQuery()
            ->getResult();

        $totaux = [
            'USD' => ['entrees' => 0, 'sorties' => 0],
            'CDF' => ['entrees' => 0, 'sorties' => 0],
        ];
        foreach ($rows as $r) {
            $totaux[$r['devise']] = [
                'entrees' => (float) $r['entrees'],
                'sorties' => (float) $r['sorties'],
            ];
        }
        return $totaux;
    }
}