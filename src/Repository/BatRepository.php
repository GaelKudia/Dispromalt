<?php

namespace App\Repository;

use App\Entity\Bat;
use App\Entity\Service;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Bat>
 */
class BatRepository extends ServiceEntityRepository
{
    public const PAR_PAGE = 20;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Bat::class);
    }

    /**
     * @param list<string>|null $visibles statuts visibles (null = tous), voir DroitsBat::statutsVisibles
     * @param list<string>|null $filtre   statuts demandés à l'écran (null = pas de filtre)
     *
     * @return Paginator<Bat>
     */
    public function page(User $user, ?array $visibles, ?array $filtre, string $recherche, bool $soudure, int $page, ?Service $atelier = null): Paginator
    {
        // Le suivi et l'atelier servent à afficher le stade de chaque fiche : chargés en une fois.
        $qb = $this->visibles($user, $visibles, $atelier)
            ->leftJoin('b.suivis', 'suivi')->addSelect('suivi')
            ->leftJoin('b.atelier', 'lieu')->addSelect('lieu')
            ->setFirstResult(($page - 1) * self::PAR_PAGE)
            ->setMaxResults(self::PAR_PAGE);

        if ($filtre !== null) {
            $qb->andWhere('b.statut IN (:filtre)')->setParameter('filtre', $filtre);
        }
        if ($soudure) {
            $qb->andWhere('b.soudure = true');
        }
        if ($recherche !== '') {
            $ou = 'b.client LIKE :q OR b.numeroFacture LIKE :q OR b.campagne LIKE :q OR b.commercialNom LIKE :q';
            // Numéro de fiche : « 306/026 », ou « 306 » seul
            if (preg_match('#^(\d{1,9})(?:/(\d{3}))?$#', $recherche, $m)) {
                $ou .= isset($m[2]) ? ' OR (b.sequence = :seq AND b.annee = :annee)' : ' OR b.sequence = :seq';
                $qb->setParameter('seq', (int) $m[1]);
                if (isset($m[2])) {
                    $qb->setParameter('annee', 2000 + (int) $m[2]);
                }
            }
            $qb->andWhere($ou)->setParameter('q', '%' . addcslashes($recherche, '%_\\') . '%');
        }

        // À faire : le délai le plus proche d'abord. Historique : le plus récent d'abord.
        $termine = $filtre === null || array_diff($filtre, [Bat::STATUT_LIVRE, Bat::STATUT_ANNULE]) === [];
        $termine ? $qb->orderBy('b.id', 'DESC') : $qb->orderBy('b.dateLivraison', 'ASC')->addOrderBy('b.id', 'ASC');

        return new Paginator($qb->getQuery(), true);
    }

    /**
     * @param list<string>|null $visibles
     *
     * @return array<string, int> statut => nombre de fiches
     */
    public function compterParStatut(User $user, ?array $visibles, ?Service $atelier = null): array
    {
        $lignes = $this->visibles($user, $visibles, $atelier)
            ->select('b.statut AS statut, COUNT(b.id) AS nb')
            ->groupBy('b.statut')
            ->getQuery()->getArrayResult();

        return array_map('intval', array_column($lignes, 'nb', 'statut'));
    }

    /**
     * @param list<string>|null $visibles
     * @param Service|null      $atelier  atelier de l'utilisateur (Digital 1) : seulement ses fiches (voir DroitsBat::atelierDe)
     */
    private function visibles(User $user, ?array $visibles, ?Service $atelier = null): QueryBuilder
    {
        $qb = $this->createQueryBuilder('b');
        if ($visibles !== null) {
            $etape = $atelier !== null ? 'b.statut IN (:visibles) AND (b.atelier = :atelier OR b.atelier IS NULL)' : 'b.statut IN (:visibles)';
            $qb->andWhere("($etape) OR b.commercial = :user")
                ->setParameter('visibles', $visibles ?: [''])
                ->setParameter('user', $user);
            if ($atelier !== null) {
                $qb->setParameter('atelier', $atelier);
            }
        }

        return $qb;
    }
}
