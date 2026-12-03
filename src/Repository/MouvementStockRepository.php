<?php

namespace App\Repository;

use App\Entity\Article;
use App\Entity\ArticleAttribut;
use App\Entity\MouvementStock;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class MouvementStockRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MouvementStock::class);
    }

    /**
     * Fiche de stock : S.I + Entrées - Sorties = S.F sur une période.
     */
    public function getFicheStock(
        \DateTimeInterface $dateDebut,
        \DateTimeInterface $dateFin,
        ?Article $article = null,
        ?ArticleAttribut $attribut = null
    ): array {
        // 1. Mouvements de la période, EN EXCLUANT les saisies initiales
        //    (elles constituent le Stock Initial, pas une entrée de la période)
        $qb = $this->createQueryBuilder('m')
            ->leftJoin('m.article', 'a')->addSelect('a')
            ->leftJoin('m.attribut', 'attr')->addSelect('attr')
            ->leftJoin('m.effectuePar', 'u')->addSelect('u')
            ->where('m.dateMouvement BETWEEN :debut AND :fin')
            ->andWhere('m.motif != :saisieInitiale')
            ->setParameter('debut', $dateDebut)
            ->setParameter('fin', $dateFin)
            ->setParameter('saisieInitiale', MouvementStock::MOTIF_SAISIE_INITIALE)
            ->orderBy('m.dateMouvement', 'ASC');

        if ($article) {
            $qb->andWhere('m.article = :article')->setParameter('article', $article);
        }
        if ($attribut) {
            $qb->andWhere('m.attribut = :attribut')->setParameter('attribut', $attribut);
        }

        $mouvements = $qb->getQuery()->getResult();

        // 2. Récupérer AUSSI les articles/attributs qui n'ont QUE des saisies initiales
        //    (sinon ils n'apparaîtraient pas dans la fiche)
        $qbSaisies = $this->createQueryBuilder('m')
            ->leftJoin('m.article', 'a')->addSelect('a')
            ->leftJoin('m.attribut', 'attr')->addSelect('attr')
            ->where('m.motif = :saisieInitiale')
            ->setParameter('saisieInitiale', MouvementStock::MOTIF_SAISIE_INITIALE)
            ->orderBy('m.dateMouvement', 'ASC');

        if ($article) {
            $qbSaisies->andWhere('m.article = :article')->setParameter('article', $article);
        }
        if ($attribut) {
            $qbSaisies->andWhere('m.attribut = :attribut')->setParameter('attribut', $attribut);
        }

        $saisiesInitiales = $qbSaisies->getQuery()->getResult();

        // 3. Regrouper par (article, attribut)
        $lignes = [];

        // 3a. Traiter les mouvements normaux (ENTREE / SORTIE / AJUSTEMENT) de la période
        foreach ($mouvements as $m) {
            $key = ($m->getArticle()?->getId() ?? 0) . '_' . ($m->getAttribut()?->getId() ?? 'null');
            if (!isset($lignes[$key])) {
                $lignes[$key] = [
                    'article'      => $m->getArticle(),
                    'attribut'     => $m->getAttribut(),
                    'stockInitial' => null,  // calculé plus bas
                    'entrees'      => 0,
                    'sorties'      => 0,
                    'ajustements'  => 0,
                    'mouvements'   => [],
                ];
            }
            $lignes[$key]['mouvements'][] = $m;

            if ($m->getType() === MouvementStock::TYPE_ENTREE) {
                $lignes[$key]['entrees'] += $m->getQuantite();
            } elseif ($m->getType() === MouvementStock::TYPE_SORTIE) {
                $lignes[$key]['sorties'] += $m->getQuantite();
            } else {
                $lignes[$key]['ajustements'] += ($m->getQuantiteApres() - $m->getQuantiteAvant());
            }
        }

        // 3b. Ajouter les articles/attributs qui n'ont que des saisies initiales
        foreach ($saisiesInitiales as $m) {
            $key = ($m->getArticle()?->getId() ?? 0) . '_' . ($m->getAttribut()?->getId() ?? 'null');
            if (!isset($lignes[$key])) {
                $lignes[$key] = [
                    'article'      => $m->getArticle(),
                    'attribut'     => $m->getAttribut(),
                    'stockInitial' => null,
                    'entrees'      => 0,
                    'sorties'      => 0,
                    'ajustements'  => 0,
                    'mouvements'   => [],
                ];
            }
        }

        // 4. Calculer le stock initial ET le stock final pour chaque ligne
        foreach ($lignes as &$l) {
            $l['stockInitial'] = $this->getStockAvantDate(
                $l['article'],
                $l['attribut'],
                $dateDebut
            );
            $l['stockFinal'] = $l['stockInitial'] + $l['entrees'] - $l['sorties'] + $l['ajustements'];
        }
        unset($l); // bonne pratique après foreach par référence

        return $lignes;
    }

    public function getStockAvantDate(Article $article, ?ArticleAttribut $attribut, \DateTimeInterface $date): int
    {
        // 1. Chercher le DERNIER mouvement (quel qu'il soit) avant la date.
        //    C'est le stock "théorique" à la veille de la période.
        $qb = $this->createQueryBuilder('m')
            ->select('m.quantiteApres')
            ->where('m.article = :article')
            ->andWhere('m.dateMouvement < :date')
            ->setParameter('article', $article)
            ->setParameter('date', $date)
            ->orderBy('m.dateMouvement', 'DESC')
            ->addOrderBy('m.id', 'DESC')
            ->setMaxResults(1);

        if ($attribut) {
            $qb->andWhere('m.attribut = :attribut')->setParameter('attribut', $attribut);
        } else {
            $qb->andWhere('m.attribut IS NULL');
        }

        $result = $qb->getQuery()->getOneOrNullResult();

        // Si on a trouvé un mouvement avant la date, c'est notre Stock Initial.
        if ($result) {
            return (int) $result['quantiteApres'];
        }

        // 2. Si AUCUN mouvement n'existe avant la date (tout premier exercice),
        //    on prend la PREMIÈRE saisie initiale comme point de départ.
        $qb2 = $this->createQueryBuilder('m')
            ->select('m.quantiteApres')
            ->where('m.article = :article')
            ->andWhere('m.motif = :saisieInitiale')
            ->setParameter('article', $article)
            ->setParameter('saisieInitiale', MouvementStock::MOTIF_SAISIE_INITIALE)
            ->orderBy('m.dateMouvement', 'ASC')
            ->addOrderBy('m.id', 'ASC')
            ->setMaxResults(1);

        if ($attribut) {
            $qb2->andWhere('m.attribut = :attribut')->setParameter('attribut', $attribut);
        } else {
            $qb2->andWhere('m.attribut IS NULL');
        }

        $first = $qb2->getQuery()->getOneOrNullResult();

        // 3. Si vraiment rien n'existe, le stock de départ est 0.
        return $first ? (int) $first['quantiteApres'] : 0;
    }

    public function getHistoriqueArticle(Article $article): array
    {
        return $this->createQueryBuilder('m')
            ->leftJoin('m.attribut', 'attr')->addSelect('attr')
            ->leftJoin('m.effectuePar', 'u')->addSelect('u')
            ->where('m.article = :article')
            ->setParameter('article', $article)
            ->orderBy('m.dateMouvement', 'DESC')
            ->getQuery()
            ->getResult();
    }
}