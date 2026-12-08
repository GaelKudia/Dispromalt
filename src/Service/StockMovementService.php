<?php

namespace App\Service;

use App\Entity\Article;
use App\Entity\ArticleAttribut;
use App\Entity\MouvementStock;
use App\Entity\User;
use App\Exception\StockException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Point d'entrée UNIQUE pour toute variation de quantité en stock.
 *
 * Règles de traçabilité :
 *  - le journal (MouvementStock) fait foi ; ArticleAttribut.quantite en est le reflet,
 *    Article.quantite n'est qu'un total recalculé (somme des variantes) ;
 *  - chaque mouvement porte toujours sa variante (attribut) ;
 *  - une sortie supérieure au stock est REFUSÉE (plus de remise à 0 silencieuse) ;
 *  - un mouvement n'est jamais modifié : on corrige par un nouveau mouvement.
 */
class StockMovementService
{
    public function __construct(
        private EntityManagerInterface $em,
        private StockEtatService $etat
    ) {}

    /**
     * Enregistre un mouvement ET met à jour les quantités.
     *
     * $quantite : ENTREE / SORTIE → quantité du mouvement (> 0)
     *             AJUSTEMENT      → nouvelle quantité cible (>= 0)
     *
     * Si la méthode est appelée dans une transaction, la variante est verrouillée
     * (SELECT … FOR UPDATE) et relue pour éviter deux sorties simultanées du même stock.
     *
     * @throws StockException
     */
    public function record(
        Article $article,
        ?ArticleAttribut $attribut,
        string $type,
        string $motif,
        int $quantite,
        ?User $user = null,
        ?string $reference = null,
        ?string $commentaire = null,
        ?\DateTimeInterface $date = null
    ): MouvementStock {
        $this->assertMouvementsAutorises();

        if ($type === MouvementStock::TYPE_AJUSTEMENT ? $quantite < 0 : $quantite <= 0) {
            throw StockException::quantiteInvalide($quantite);
        }

        $attribut = $this->resoudreVariante($article, $attribut, $user);
        $this->verrouillerArticle($article);
        $this->verrouiller($attribut);
        $this->reprendreStockArticle($article, $attribut, $user);

        $quantiteAvant = (int) ($attribut->getQuantite() ?? 0);

        switch ($type) {
            case MouvementStock::TYPE_ENTREE:
                $quantiteApres = $quantiteAvant + $quantite;
                $quantiteMvt   = $quantite;
                break;
            case MouvementStock::TYPE_SORTIE:
                if ($quantite > $quantiteAvant) {
                    throw StockException::stockInsuffisant(
                        $article->getNom() . ' [' . $attribut->getValeur() . ']',
                        $quantiteAvant,
                        $quantite
                    );
                }
                $quantiteApres = $quantiteAvant - $quantite;
                $quantiteMvt   = $quantite;
                break;
            case MouvementStock::TYPE_AJUSTEMENT:
                $quantiteApres = $quantite;
                $quantiteMvt   = abs($quantiteApres - $quantiteAvant);
                break;
            default:
                throw new \InvalidArgumentException('Type de mouvement inconnu : ' . $type);
        }

        $attribut->setQuantite($quantiteApres);
        $this->recalculerTotalArticle($article);

        return $this->creerMouvement(
            $article, $attribut, $type, $motif, $quantiteMvt,
            $quantiteAvant, $quantiteApres, $user, $reference, $commentaire, $date
        );
    }

    /**
     * Écriture d'ouverture : journalise un stock DÉJÀ présent physiquement
     * (reprise de données) sans modifier la quantité.
     */
    public function ouvrir(
        ArticleAttribut $attribut,
        \DateTimeInterface $date,
        ?User $user,
        ?string $reference,
        ?string $commentaire
    ): ?MouvementStock {
        $this->assertMouvementsAutorises();

        $quantite = (int) ($attribut->getQuantite() ?? 0);
        if ($quantite <= 0) {
            return null;
        }

        return $this->creerMouvement(
            $attribut->getArticle(), $attribut,
            MouvementStock::TYPE_ENTREE, MouvementStock::MOTIF_SAISIE_INITIALE,
            $quantite, 0, $quantite, $user, $reference, $commentaire, $date
        );
    }

    /**
     * Écriture de régularisation : aligne le journal sur la quantité physique
     * enregistrée (sans la modifier), avec un motif obligatoire.
     * Retourne null s'il n'y a aucun écart.
     */
    public function regulariser(ArticleAttribut $attribut, ?User $user, string $commentaire): ?MouvementStock
    {
        $this->assertMouvementsAutorises();

        $commentaire = trim($commentaire);
        if ($commentaire === '') {
            throw new StockException('Un motif de régularisation est obligatoire.');
        }

        $soldeJournal = $this->soldeJournal($attribut);
        $physique     = (int) ($attribut->getQuantite() ?? 0);

        if ($soldeJournal === $physique) {
            return null;
        }

        return $this->creerMouvement(
            $attribut->getArticle(), $attribut,
            MouvementStock::TYPE_AJUSTEMENT, MouvementStock::MOTIF_CORRECTION,
            abs($physique - $soldeJournal), $soldeJournal, $physique,
            $user, 'Régularisation journal — variante #' . $attribut->getId(), $commentaire, null
        );
    }

    /** Solde théorique d'une variante d'après le journal (stock initial + entrées − sorties ± ajustements). */
    public function soldeJournal(ArticleAttribut $attribut): int
    {
        return $this->soldesJournal([$attribut])[(int) $attribut->getId()] ?? 0;
    }

    /**
     * Soldes du journal par variante, depuis l'inventaire d'ouverture.
     *
     * @param ArticleAttribut[]|null $attributs null = toutes les variantes
     * @return array<int, int> [attributId => solde]
     */
    public function soldesJournal(?array $attributs = null): array
    {
        return $this->etat->soldesJournal($attributs);
    }

    /** Quantité disponible pour une variante (ou pour l'article entier si aucune variante n'est précisée). */
    public function quantiteDisponible(Article $article, ?ArticleAttribut $attribut): int
    {
        if ($attribut === null || ($attribut->getQuantite() === null && $article->getAttributs()->count() === 1)) {
            return $this->quantiteArticle($article);
        }
        return (int) ($attribut->getQuantite() ?? 0);
    }

    /**
     * Une demande peut se faire SANS variante si et seulement si l'article a été
     * enregistré sans attribut : aucune variante, ou uniquement la variante « Standard »
     * créée automatiquement. Dès que l'article a une vraie variante (couleur, dimension…),
     * même une seule, la demande doit préciser laquelle.
     */
    public function exigeVariante(Article $article): bool
    {
        $variantes = $article->getAttributs();
        if ($variantes->count() > 1) {
            return true;
        }

        foreach ($variantes as $variante) {
            if (!$variante->estStandard()) {
                return true;
            }
        }

        return false;
    }

    /** Quantité totale réelle d'un article = somme de ses variantes. */
    public function quantiteArticle(Article $article): int
    {
        $variantes = $article->getAttributs();
        // Article sans variante, ou ancien stock tenu sur l'article (variante unique non renseignée)
        if ($variantes->isEmpty() || ($variantes->count() === 1 && $variantes->first()->getQuantite() === null)) {
            return (int) ($article->getQuantite() ?? 0);
        }
        $total = 0;
        foreach ($article->getAttributs() as $attr) {
            $total += (int) ($attr->getQuantite() ?? 0);
        }
        return $total;
    }

    /**
     * Mouvement issu de la validation d'un inventaire (réservé à InventaireService) :
     * met la variante à la quantité comptée et journalise, sans le blocage « inventaire en cours ».
     *
     * $type : TYPE_OUVERTURE (stock initial) ou TYPE_AJUSTEMENT (écart d'inventaire périodique)
     */
    public function journaliserInventaire(
        ArticleAttribut $attribut,
        string $type,
        int $quantiteComptee,
        ?User $user,
        string $reference,
        string $commentaire,
        \DateTimeInterface $date
    ): MouvementStock {
        $article = $attribut->getArticle();
        $this->verrouillerArticle($article);
        $this->verrouiller($attribut);
        $avant = $this->quantiteDisponible($article, $attribut);

        $attribut->setQuantite($quantiteComptee);
        $this->recalculerTotalArticle($article);

        return $this->creerMouvement(
            $article, $attribut, $type, MouvementStock::MOTIF_INVENTAIRE,
            $type === MouvementStock::TYPE_OUVERTURE ? $quantiteComptee : abs($quantiteComptee - $avant),
            $avant, $quantiteComptee, $user, $reference, $commentaire, $date, true
        );
    }

    /** Pendant un comptage d'inventaire, le stock est gelé. */
    private function assertMouvementsAutorises(): void
    {
        $enCours = $this->etat->inventaireEnCours();
        if ($enCours !== null) {
            throw new StockException(sprintf(
                'Inventaire %s en cours (comptage du %s) : les mouvements de stock sont bloqués jusqu\'à sa validation ou son annulation.',
                $enCours->getNumero(),
                $enCours->getDateInventaire()->format('d/m/Y')
            ));
        }
    }

    /**
     * Garantit qu'un mouvement porte toujours une variante :
     *  - variante fournie → contrôle qu'elle appartient bien à l'article ;
     *  - article avec une seule variante → celle-ci ;
     *  - article sans variante → création d'une variante « Standard » qui reprend
     *    la quantité existante de l'article, avec son écriture d'ouverture ;
     *  - plusieurs variantes → refus (on ne devine pas).
     */
    private function resoudreVariante(Article $article, ?ArticleAttribut $attribut, ?User $user): ArticleAttribut
    {
        if ($attribut !== null) {
            if ($attribut->getArticle() !== null && $attribut->getArticle() !== $article) {
                throw new StockException(sprintf(
                    'La variante « %s » n\'appartient pas à l\'article « %s ».',
                    $attribut->getValeur(),
                    $article->getNom()
                ));
            }
            return $attribut;
        }

        $variantes = $article->getAttributs();
        if ($variantes->count() === 1) {
            return $variantes->first();
        }
        if ($variantes->count() > 1) {
            throw StockException::varianteAmbigue((string) $article->getNom());
        }

        $standard = new ArticleAttribut();
        $standard->setCouleur('Standard');
        $standard->setQuantite((int) ($article->getQuantite() ?? 0));
        $article->addAttribut($standard);
        $this->em->persist($standard);

        $this->ouvrir(
            $standard,
            new \DateTime(),
            $user,
            'Création variante Standard — article #' . $article->getId(),
            'Reprise du stock de l\'article (sans variante)'
        );

        return $standard;
    }

    /**
     * Dans une transaction : verrouille la ligne de la variante (SELECT … FOR UPDATE).
     * Elle est relue depuis la base uniquement si sa quantité n'a pas déjà été modifiée
     * en mémoire (sinon refresh() effacerait un mouvement précédent non encore flushé).
     */
    private function verrouiller(ArticleAttribut $attribut): void
    {
        if ($attribut->getId() === null || !$this->em->getConnection()->isTransactionActive()) {
            return;
        }

        if ($this->quantiteModifieeEnMemoire($attribut)) {
            $this->em->lock($attribut, LockMode::PESSIMISTIC_WRITE);
        } else {
            $this->em->refresh($attribut, LockMode::PESSIMISTIC_WRITE);
        }
    }

    /**
     * Dans une transaction : verrouille la ligne de l'article (SELECT … FOR UPDATE).
     * Deux mouvements sur des variantes différentes du même article passent ainsi
     * l'un après l'autre, et le total recalculé ne repose pas sur des valeurs périmées.
     */
    private function verrouillerArticle(Article $article): void
    {
        if ($article->getId() === null || !$this->em->getConnection()->isTransactionActive()) {
            return;
        }
        $this->em->lock($article, LockMode::PESSIMISTIC_WRITE);
    }

    private function quantiteModifieeEnMemoire(ArticleAttribut $attribut): bool
    {
        $original = $this->em->getUnitOfWork()->getOriginalEntityData($attribut);
        return array_key_exists('quantite', $original) && $original['quantite'] !== $attribut->getQuantite();
    }

    /**
     * Ancien stock tenu au niveau de l'article (variante unique jamais renseignée, NULL) :
     * la quantité de l'article est reportée sur la variante, avec son écriture d'ouverture.
     */
    private function reprendreStockArticle(Article $article, ArticleAttribut $attribut, ?User $user): void
    {
        if ($attribut->getQuantite() !== null
            || $article->getAttributs()->count() !== 1
            || (int) ($article->getQuantite() ?? 0) <= 0
        ) {
            return;
        }

        $attribut->setQuantite((int) $article->getQuantite());
        $this->ouvrir(
            $attribut,
            new \DateTime(),
            $user,
            'Reprise stock article #' . $article->getId(),
            'Reprise du stock tenu au niveau de l\'article (variante non renseignée)'
        );
    }

    private function recalculerTotalArticle(Article $article): void
    {
        // Dans une transaction (article verrouillé), les autres variantes sont relues :
        // une livraison concurrente a pu les modifier depuis leur chargement.
        // Celles déjà modifiées en mémoire (mouvement non encore flushé) sont gardées telles quelles.
        if ($this->em->getConnection()->isTransactionActive()) {
            foreach ($article->getAttributs() as $attr) {
                if ($attr->getId() !== null && !$this->quantiteModifieeEnMemoire($attr)) {
                    $this->em->refresh($attr);
                }
            }
        }

        $total = 0;
        foreach ($article->getAttributs() as $attr) {
            $total += (int) ($attr->getQuantite() ?? 0);
        }
        $article->setQuantite($total);
    }

    private function creerMouvement(
        Article $article,
        ArticleAttribut $attribut,
        string $type,
        string $motif,
        int $quantite,
        int $quantiteAvant,
        int $quantiteApres,
        ?User $user,
        ?string $reference,
        ?string $commentaire,
        ?\DateTimeInterface $date,
        bool $inventaire = false
    ): MouvementStock {
        $ouverture = $this->etat->dateOuverture();
        if (!$inventaire && $date !== null && $ouverture !== null && $date < $ouverture) {
            throw new StockException(sprintf(
                'Date refusée : aucun mouvement ne peut être daté avant l\'ouverture du stock (%s).',
                $ouverture->format('d/m/Y H:i')
            ));
        }

        if (!$article->getAttributs()->contains($attribut)) {
            $article->addAttribut($attribut);
        }

        $mvt = new MouvementStock();
        $mvt->setArticle($article);
        $mvt->setAttribut($attribut);
        $mvt->setType($type);
        $mvt->setMotif($motif);
        $mvt->setQuantite($quantite);
        $mvt->setQuantiteAvant($quantiteAvant);
        $mvt->setQuantiteApres($quantiteApres);
        $mvt->setEffectuePar($user);
        $mvt->setReference($reference !== null ? mb_substr($reference, 0, 255) : null);
        $mvt->setCommentaire($commentaire);
        $mvt->setDateMouvement($date ? \DateTime::createFromInterface($date) : new \DateTime());

        $this->em->persist($mvt);
        return $mvt;
    }
}
