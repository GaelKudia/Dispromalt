<?php

namespace App\Repository;

use App\Entity\Visite;
use App\Service\FiltreVisiteurs;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Visite>
 */
class VisiteRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Visite::class);
    }

    /**
     * Visites / RDV DG sur une journée donnée.
     *
     * @return Visite[]
     */
    public function findByJourDG(\DateTimeInterface $jour): array
    {
        $debut = (clone $jour)->setTime(0, 0, 0);
        $fin   = (clone $jour)->setTime(23, 59, 59);

        return $this->createQueryBuilder('v')
            ->where('v.avecDG = :oui')
            ->andWhere('v.dateArrivee BETWEEN :debut AND :fin')
            ->setParameter('oui', true)
            ->setParameter('debut', $debut)
            ->setParameter('fin', $fin)
            ->orderBy('v.dateArrivee', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Compte les RDV DG par jour sur une plage (stats).
     */
    public function compterParJourDG(\DateTimeInterface $debut, \DateTimeInterface $fin): array
    {
        $conn = $this->getEntityManager()->getConnection();

        $sql = "
            SELECT DATE(v.date_arrivee) AS jour, COUNT(v.id) AS nb
            FROM visite v
            WHERE v.avec_dg = 1
              AND v.date_arrivee BETWEEN :debut AND :fin
            GROUP BY DATE(v.date_arrivee)
            ORDER BY jour ASC
        ";

        $stmt = $conn->prepare($sql);
        $stmt->bindValue('debut', $debut->format('Y-m-d 00:00:00'));
        $stmt->bindValue('fin',   $fin->format('Y-m-d 23:59:59'));

        return $stmt->executeQuery()->fetchAllAssociative();
    }

    /**
     * RDV délégués à un utilisateur donné (via responsableDelegue).
     *
     * @return Visite[]
     */
    public function findPourDelegue(int $userId): array
    {
        return $this->createQueryBuilder('v')
            ->where('v.responsableDelegue = :uid')
            ->andWhere('v.statut NOT IN (:exclus)')
            ->setParameter('uid', $userId)
            ->setParameter('exclus', ['ANNULE', 'TERMINE'])
            ->orderBy('v.dateArrivee', 'ASC')
            ->getQuery()
            ->getResult();
    }

    // ───── Visiteurs reçus par l'accueil ─────

    /** Visiteur reçu = accueilli, encore présent (VALIDE) ou reparti (TERMINE). */
    private function qbRecus(FiltreVisiteurs $f): QueryBuilder
    {
        $qb = $this->createQueryBuilder('v')
            ->where('v.statut IN (:recus)')
            ->setParameter('recus', ['VALIDE', 'TERMINE']);

        if ($f->du) {
            $qb->andWhere('v.dateArrivee >= :du')->setParameter('du', $f->du);
        }
        if ($f->au) {
            $qb->andWhere('v.dateArrivee < :lendemain')->setParameter('lendemain', $f->au->modify('+1 day'));
        }
        if ($f->nom !== '') {
            $qb->andWhere('v.nomVisiteur LIKE :nom')->setParameter('nom', '%' . addcslashes($f->nom, '\\%_') . '%');
        }
        if ($f->societe !== '') {
            $qb->andWhere('v.societe LIKE :societe')->setParameter('societe', '%' . addcslashes($f->societe, '\\%_') . '%');
        }

        return $qb;
    }

    /** @return Visite[] du plus récent au plus ancien */
    public function recus(FiltreVisiteurs $f, ?int $max = null): array
    {
        return $this->qbRecus($f)
            ->orderBy('v.dateArrivee', 'DESC')->addOrderBy('v.id', 'DESC')
            ->setMaxResults($max)
            ->getQuery()->getResult();
    }

    /** @return array{lignes: Visite[], page: int, pages: int, parPage: int} */
    public function pageRecus(FiltreVisiteurs $f, int $page, int $parPage = 10): array
    {
        $pages = max(1, (int) ceil($this->compterRecus($f)['recus'] / $parPage));
        $page  = min(max(1, $page), $pages);

        return [
            'lignes'  => $this->qbRecus($f)
                ->orderBy('v.dateArrivee', 'DESC')->addOrderBy('v.id', 'DESC')
                ->setFirstResult(($page - 1) * $parPage)->setMaxResults($parPage)
                ->getQuery()->getResult(),
            'page'    => $page,
            'pages'   => $pages,
            'parPage' => $parPage,
        ];
    }

    /** @return array{recus: int, presents: int, sortis: int, societes: int} */
    public function compterRecus(FiltreVisiteurs $f): array
    {
        $r = $this->qbRecus($f)
            ->select("COUNT(v.id) AS recus, SUM(CASE WHEN v.statut = 'VALIDE' THEN 1 ELSE 0 END) AS presents, COUNT(DISTINCT v.societe) AS societes")
            ->getQuery()->getSingleResult();

        return [
            'recus'    => (int) $r['recus'],
            'presents' => (int) $r['presents'],
            'sortis'   => (int) $r['recus'] - (int) $r['presents'],
            'societes' => (int) $r['societes'],
        ];
    }

    /**
     * @param 'societe'|'departement' $champ
     *
     * @return list<array{libelle: string, nb: int}> du plus fréquent au moins fréquent
     */
    public function repartition(FiltreVisiteurs $f, string $champ, string $libelleVide): array
    {
        $lignes = $this->qbRecus($f)
            ->select("v.$champ AS libelle, COUNT(v.id) AS nb")
            ->groupBy("v.$champ")
            ->orderBy('nb', 'DESC')->addOrderBy('libelle', 'ASC')
            ->getQuery()->getArrayResult();

        return array_map(static fn (array $l): array => [
            'libelle' => $l['libelle'] ?? $libelleVide,
            'nb'      => (int) $l['nb'],
        ], $lignes);
    }

    /** @return string[] sociétés déjà saisies, pour proposer la même orthographe */
    public function societesConnues(): array
    {
        return $this->createQueryBuilder('v')
            ->select('v.societe')->distinct()
            ->where('v.societe IS NOT NULL')
            ->orderBy('v.societe', 'ASC')
            ->setMaxResults(500)
            ->getQuery()->getSingleColumnResult();
    }
}
