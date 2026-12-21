<?php

namespace App\Service;

use App\Entity\ArticleAttribut;
use App\Entity\Demande;
use App\Entity\Inventaire;
use App\Entity\MouvementStock;
use App\Repository\InventaireRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Lecture du stock (aucune écriture) : stock initial, fiche de stock, journal, récapitulatifs.
 *
 * Principe comptable (inventaire permanent) :
 *     Stock initial (inventaire d'ouverture) + Entrées − Sorties ± Ajustements = Stock final
 *
 * Le point de départ est la validation du dernier INVENTAIRE D'OUVERTURE. Les mouvements
 * antérieurs restent consultables (archive) mais ne participent plus aux calculs.
 * Sans inventaire d'ouverture, le calcul part de zéro sur tout le journal.
 */
class StockEtatService
{
    private bool $ouvertureChargee = false;
    private ?Inventaire $ouverture = null;

    public function __construct(
        private EntityManagerInterface $em,
        private InventaireRepository $inventaireRepo
    ) {}

    public function ouverture(): ?Inventaire
    {
        if (!$this->ouvertureChargee) {
            $this->ouverture        = $this->inventaireRepo->findDerniereOuverture();
            $this->ouvertureChargee = true;
        }
        return $this->ouverture;
    }

    /** À appeler après la validation d'un inventaire d'ouverture (cache de requête). */
    public function oublierOuverture(): void
    {
        $this->ouvertureChargee = false;
        $this->ouverture        = null;
    }

    public function dateOuverture(): ?\DateTimeInterface
    {
        return $this->ouverture()?->getDateValidation();
    }

    public function inventaireEnCours(): ?Inventaire
    {
        return $this->inventaireRepo->findEnCours();
    }

    /** Une période ne peut pas commencer avant l'ouverture : on la ramène à la date d'ouverture. */
    public function debutEffectif(\DateTimeInterface $debut): \DateTimeInterface
    {
        $ouverture = $this->dateOuverture();
        return ($ouverture !== null && $debut < $ouverture) ? $ouverture : $debut;
    }

    /** @return array<int, int> [attributId => stock initial compté à l'ouverture] */
    public function stockInitialOuverture(): array
    {
        $ouverture = $this->ouverture();
        if ($ouverture === null) {
            return [];
        }
        $rows = $this->em->createQueryBuilder()
            ->select('IDENTITY(l.attribut) AS attrId', 'l.quantiteComptee AS qte')
            ->from(\App\Entity\LigneInventaire::class, 'l')
            ->where('l.inventaire = :inv')
            ->setParameter('inv', $ouverture)
            ->getQuery()->getArrayResult();

        $base = [];
        foreach ($rows as $r) {
            $base[(int) $r['attrId']] = (int) $r['qte'];
        }
        return $base;
    }

    /**
     * Solde du journal par variante depuis l'ouverture : stock initial + entrées − sorties ± ajustements.
     *
     * @param ArticleAttribut[]|null $attributs null = toutes
     * @return array<int, int>
     */
    public function soldesJournal(?array $attributs = null): array
    {
        if ($attributs === []) {
            return [];
        }
        $base   = $this->stockInitialOuverture();
        $sommes = $this->sommes($this->dateOuverture(), null, null, $attributs);

        $ids = $attributs !== null
            ? array_map(fn (ArticleAttribut $a) => (int) $a->getId(), $attributs)
            : array_unique(array_merge(array_keys($base), array_keys($sommes)));

        $soldes = [];
        foreach ($ids as $id) {
            $s = $sommes[$id] ?? null;
            if (!isset($base[$id]) && $s === null) {
                continue; // aucune trace au journal
            }
            $soldes[$id] = ($base[$id] ?? 0) + ($s ? $this->net($s) : 0);
        }
        return $soldes;
    }

    /**
     * Fiche de stock d'une période.
     *
     * $avecSansVariante : ajoute une ligne (attribut null) par article ayant des mouvements saisis sans
     * variante, pour que les totaux de la fiche soient ceux du journal.
     *
     * @param ArticleAttribut[] $attributs
     * @return array<int, array{article: \App\Entity\Article, attribut: ?ArticleAttribut, physique: int, stockInitial: int, entrees: int, sorties: int, ajustements: int, stockFinal: int, soldeJournal: int, ecartJournal: int}>
     */
    public function ficheStock(array $attributs, \DateTimeInterface $debut, \DateTimeInterface $fin, bool $avecSansVariante = false): array
    {
        $attributs = array_values(array_filter($attributs, fn ($a) => $a instanceof ArticleAttribut && $a->getId()));
        if ($attributs === []) {
            return [];
        }

        $ouverture = $this->dateOuverture();
        $debut     = $this->debutEffectif($debut);
        $base      = $this->stockInitialOuverture();

        $avant   = $this->sommes($ouverture, $debut, null, $attributs);     // de l'ouverture au début de période (exclu)
        $periode = $fin >= $debut ? $this->sommes($debut, null, $fin, $attributs) : [];
        $total   = $this->sommes($ouverture, null, null, $attributs);       // tout depuis l'ouverture
        $zero    = ['entrees' => 0, 'sorties' => 0, 'ajustements' => 0];

        $fiche = [];
        foreach ($attributs as $attr) {
            $id  = (int) $attr->getId();
            $mvt = $periode[$id] ?? $zero;

            $stockInitial = ($base[$id] ?? 0) + $this->net($avant[$id] ?? $zero);
            $stockFinal   = $stockInitial + $this->net($mvt);
            $soldeJournal = ($base[$id] ?? 0) + $this->net($total[$id] ?? $zero);
            $physique     = (int) ($attr->getQuantite() ?? 0);

            $fiche[] = [
                'article'      => $attr->getArticle(),
                'attribut'     => $attr,
                'physique'     => $physique,
                'stockInitial' => $stockInitial,
                'entrees'      => $mvt['entrees'],
                'sorties'      => $mvt['sorties'],
                'ajustements'  => $mvt['ajustements'],
                'stockFinal'   => $stockFinal,
                'soldeJournal' => $soldeJournal,
                'ecartJournal' => $physique - $soldeJournal,
            ];
        }

        return $avecSansVariante ? array_merge($fiche, $this->lignesSansVariante($attributs, $debut, $fin)) : $fiche;
    }

    /**
     * @param ArticleAttribut[] $attributs variantes affichées : seuls leurs articles sont examinés
     * @return array<int, array<string, mixed>>
     */
    private function lignesSansVariante(array $attributs, \DateTimeInterface $debut, \DateTimeInterface $fin): array
    {
        $articles = [];
        foreach ($attributs as $a) {
            $articles[(int) $a->getArticle()->getId()] = $a->getArticle();
        }

        $ouverture = $this->dateOuverture();
        $avant     = $this->sommes($ouverture, $debut, null, null, $articles);
        $periode   = $fin >= $debut ? $this->sommes($debut, null, $fin, null, $articles) : [];
        $total     = $this->sommes($ouverture, null, null, null, $articles);
        $zero      = ['entrees' => 0, 'sorties' => 0, 'ajustements' => 0];

        $lignes = [];
        foreach (array_intersect_key($articles, $total) as $id => $article) {
            $mvt          = $periode[$id] ?? $zero;
            $stockInitial = $this->net($avant[$id] ?? $zero);
            $solde        = $this->net($total[$id]);
            if (!isset($periode[$id]) && $stockInitial === 0 && $solde === 0) {
                continue;
            }
            $lignes[] = $mvt + [
                'article'      => $article,
                'attribut'     => null,
                'physique'     => 0, // tout le stock de l'article est porté par ses variantes
                'stockInitial' => $stockInitial,
                'stockFinal'   => $stockInitial + $this->net($mvt),
                'soldeJournal' => $solde,
                'ecartJournal' => -$solde,
            ];
        }

        return $lignes;
    }

    /**
     * Journal détaillé des mouvements, filtré.
     *
     * Filtres : debut, fin (\DateTimeInterface), type, motif, categorie (id), article (texte), utilisateur (id)
     *
     * @return MouvementStock[]
     */
    public function journal(array $f, ?int $limite = null): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('m', 'a', 'attr', 'u', 'c')
            ->from(MouvementStock::class, 'm')
            ->join('m.article', 'a')
            ->leftJoin('m.attribut', 'attr')
            ->leftJoin('m.effectuePar', 'u')
            ->leftJoin('a.category', 'c')
            ->orderBy('m.dateMouvement', 'ASC')
            ->addOrderBy('m.id', 'ASC');

        if (!empty($f['debut'])) {
            $qb->andWhere('m.dateMouvement >= :debut')->setParameter('debut', $f['debut']);
        }
        if (!empty($f['fin'])) {
            $qb->andWhere('m.dateMouvement <= :fin')->setParameter('fin', $f['fin']);
        }
        if (!empty($f['type'])) {
            $qb->andWhere('m.type = :type')->setParameter('type', $f['type']);
        }
        if (!empty($f['motif'])) {
            $qb->andWhere('m.motif = :motif')->setParameter('motif', $f['motif']);
        }
        if (!empty($f['categorie'])) {
            $qb->andWhere('c.id = :cat')->setParameter('cat', (int) $f['categorie']);
        }
        if (!empty($f['article'])) {
            $qb->andWhere('a.nom LIKE :art')->setParameter('art', '%' . addcslashes((string) $f['article'], '%_') . '%');
        }
        if (!empty($f['utilisateur'])) {
            $qb->andWhere('u.id = :user')->setParameter('user', (int) $f['utilisateur']);
        }
        if ($limite !== null) {
            $qb->setMaxResults($limite);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Regroupe les mouvements d'un type par jour.
     *
     * @param MouvementStock[] $mouvements
     * @return array<string, array{date: \DateTimeInterface, nb: int, quantite: int, articles: int, lignes: MouvementStock[]}>
     */
    public function parJour(array $mouvements, string $type): array
    {
        $jours = [];
        foreach ($mouvements as $m) {
            if ($m->getType() !== $type) {
                continue;
            }
            $cle = $m->getDateMouvement()->format('Y-m-d');
            $jours[$cle] ??= ['date' => new \DateTime($cle), 'nb' => 0, 'quantite' => 0, 'articles' => [], 'lignes' => []];
            $jours[$cle]['nb']++;
            $jours[$cle]['quantite'] += $m->getQuantite();
            $jours[$cle]['articles'][$m->getAttribut()?->getId() ?? 'a' . $m->getArticle()->getId()] = true;
            $jours[$cle]['lignes'][] = $m;
        }
        foreach ($jours as &$j) {
            $j['articles'] = count($j['articles']);
        }
        unset($j);
        ksort($jours);
        return $jours;
    }

    /**
     * Totaux d'une liste de mouvements.
     *
     * @param MouvementStock[] $mouvements
     * @return array{nb: int, entrees: int, sorties: int, ajustements: int, ouvertures: int}
     */
    public function totaux(array $mouvements): array
    {
        $t = ['nb' => count($mouvements), 'entrees' => 0, 'sorties' => 0, 'ajustements' => 0, 'ouvertures' => 0];
        foreach ($mouvements as $m) {
            match ($m->getType()) {
                MouvementStock::TYPE_ENTREE     => $t['entrees'] += $m->getQuantite(),
                MouvementStock::TYPE_SORTIE     => $t['sorties'] += $m->getQuantite(),
                MouvementStock::TYPE_AJUSTEMENT => $t['ajustements'] += $m->getVariation(),
                MouvementStock::TYPE_OUVERTURE  => $t['ouvertures'] += $m->getQuantite(),
                default                         => null,
            };
        }
        return $t;
    }

    /**
     * Service demandeur des sorties liées à une demande (référence « Demande #id »).
     *
     * @param MouvementStock[] $mouvements
     * @return array<int, string> [mouvementId => département]
     */
    public function departements(array $mouvements): array
    {
        $parDemande = [];
        foreach ($mouvements as $m) {
            if (preg_match('/Demande #(\d+)/', (string) $m->getReference(), $r)) {
                $parDemande[(int) $r[1]][] = $m->getId();
            }
        }
        if ($parDemande === []) {
            return [];
        }

        $demandes = $this->em->getRepository(Demande::class)->findBy(['id' => array_keys($parDemande)]);
        $resultat = [];
        foreach ($demandes as $d) {
            foreach ($parDemande[$d->getId()] as $mvtId) {
                $resultat[$mvtId] = (string) $d->getDepartement();
            }
        }
        return $resultat;
    }

    /**
     * Sommes des mouvements par variante (hors stock initial d'ouverture).
     * $depuis : >= ; $avant : < ; $jusqua : <=
     *
     * @param ArticleAttribut[]|null $attributs
     * @param array<int, \App\Entity\Article>|null $sansVariante si fourni : mouvements sans variante de ces articles, par article
     * @return array<int, array{entrees: int, sorties: int, ajustements: int}>
     */
    private function sommes(
        ?\DateTimeInterface $depuis,
        ?\DateTimeInterface $avant,
        ?\DateTimeInterface $jusqua,
        ?array $attributs,
        ?array $sansVariante = null
    ): array {
        $cle = $sansVariante === null ? 'm.attribut' : 'm.article';
        $qb = $this->em->createQueryBuilder()
            ->select(
                'IDENTITY(' . $cle . ') AS attrId',
                'SUM(CASE WHEN m.type = :e THEN m.quantite ELSE 0 END) AS sumE',
                'SUM(CASE WHEN m.type = :s THEN m.quantite ELSE 0 END) AS sumS',
                'SUM(CASE WHEN m.type = :a THEN m.quantiteApres - m.quantiteAvant ELSE 0 END) AS sumA'
            )
            ->from(MouvementStock::class, 'm')
            ->where($sansVariante === null ? 'm.attribut IS NOT NULL' : 'm.attribut IS NULL')
            ->andWhere('m.type != :o')
            ->setParameter('e', MouvementStock::TYPE_ENTREE)
            ->setParameter('s', MouvementStock::TYPE_SORTIE)
            ->setParameter('a', MouvementStock::TYPE_AJUSTEMENT)
            ->setParameter('o', MouvementStock::TYPE_OUVERTURE)
            ->groupBy($cle);

        if ($depuis !== null) {
            $qb->andWhere('m.dateMouvement >= :depuis')->setParameter('depuis', $depuis);
        }
        if ($avant !== null) {
            $qb->andWhere('m.dateMouvement < :avant')->setParameter('avant', $avant);
        }
        if ($jusqua !== null) {
            $qb->andWhere('m.dateMouvement <= :jusqua')->setParameter('jusqua', $jusqua);
        }
        if ($sansVariante !== null) {
            $qb->andWhere('m.article IN (:articles)')->setParameter('articles', array_keys($sansVariante));
        }
        if ($attributs !== null) {
            $qb->andWhere('m.attribut IN (:attrs)')->setParameter('attrs', $attributs);
        }

        $resultat = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $resultat[(int) $row['attrId']] = [
                'entrees'     => (int) $row['sumE'],
                'sorties'     => (int) $row['sumS'],
                'ajustements' => (int) $row['sumA'],
            ];
        }
        return $resultat;
    }

    private function net(array $s): int
    {
        return $s['entrees'] - $s['sorties'] + $s['ajustements'];
    }
}
