<?php

namespace App\Service;

use App\Entity\ArticleAttribut;
use App\Entity\Inventaire;
use App\Entity\LigneInventaire;
use App\Entity\MouvementStock;
use App\Entity\User;
use App\Exception\StockException;
use App\Repository\InventaireRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Procédure d'inventaire physique :
 *   1. creer()    → une ligne par variante de TOUS les articles (même à 0), stock gelé
 *   2. compter()  → saisie (et recomptage) des quantités physiques, brouillon modifiable
 *   3. valider()  → OUVERTURE : stock initial = compté, point de départ du journal
 *                   PERIODIQUE : écarts passés en ajustements INVENTAIRE
 *   ou annuler()  → libère le stock, rien n'est journalisé
 */
class InventaireService
{
    public function __construct(
        private EntityManagerInterface $em,
        private InventaireRepository $repo,
        private StockMovementService $stock,
        private StockEtatService $etat
    ) {}

    public function creer(string $type, \DateTimeInterface $date, bool $aveugle, ?string $commentaire, ?User $user): Inventaire
    {
        if (!in_array($type, [Inventaire::TYPE_OUVERTURE, Inventaire::TYPE_PERIODIQUE], true)) {
            throw new StockException('Type d\'inventaire inconnu.');
        }
        if ($date > new \DateTime('today')) {
            throw new StockException('La date de comptage ne peut pas être dans le futur : créez l\'inventaire le jour du comptage.');
        }
        if (($enCours = $this->repo->findEnCours()) !== null) {
            throw new StockException(sprintf('L\'inventaire %s est déjà en cours : validez-le ou annulez-le d\'abord.', $enCours->getNumero()));
        }
        $ouverture = $this->etat->dateOuverture();
        if ($type === Inventaire::TYPE_PERIODIQUE && $ouverture === null) {
            throw new StockException('Faites d\'abord l\'inventaire d\'ouverture : il fixe le stock initial.');
        }

        $inv = (new Inventaire())
            ->setType($type)
            ->setDateInventaire(\DateTime::createFromInterface($date))
            ->setComptageAveugle($aveugle)
            ->setCommentaire($commentaire !== null && trim($commentaire) !== '' ? trim($commentaire) : null)
            ->setCreePar($user)
            ->setNumero($this->repo->prochainNumero($date));

        // Toutes les variantes de tous les articles, triées par catégorie puis article
        $attributs = $this->em->createQueryBuilder()
            ->select('attr', 'a', 'c')
            ->from(ArticleAttribut::class, 'attr')
            ->join('attr.article', 'a')
            ->leftJoin('a.category', 'c')
            ->orderBy('c.nom', 'ASC')
            ->addOrderBy('a.nom', 'ASC')
            ->addOrderBy('attr.id', 'ASC')
            ->getQuery()->getResult();

        $position = 0;
        foreach ($attributs as $attr) {
            $article = $attr->getArticle();
            $ligne = (new LigneInventaire())
                ->setAttribut($attr)
                ->setPosition(++$position)
                ->setDesignation((string) $article->getNom())
                ->setVariante($attr->getValeur())
                ->setCategorie($article->getCategory()?->getNom())
                ->setQuantiteSysteme($this->stock->quantiteDisponible($article, $attr));
            $inv->addLigne($ligne);
        }

        if ($position === 0) {
            throw new StockException('Aucun article en base : rien à inventorier.');
        }

        $this->em->persist($inv);
        $this->em->flush();
        return $inv;
    }

    /**
     * Enregistre les quantités comptées (brouillon). Une valeur vide laisse la ligne « non comptée ».
     *
     * @param array<int|string, mixed> $quantites    [ligneId => quantité]
     * @param array<int|string, mixed> $observations [ligneId => texte]
     * @return int nombre de lignes modifiées
     */
    public function compter(Inventaire $inv, array $quantites, array $observations, ?User $user): int
    {
        $this->assertBrouillon($inv);

        $modifiees = 0;
        foreach ($inv->getLignes() as $ligne) {
            $id = $ligne->getId();
            if (!array_key_exists($id, $quantites) && !array_key_exists($id, $observations)) {
                continue;
            }

            $brut = trim((string) ($quantites[$id] ?? ''));
            if ($brut === '') {
                $qte = null;
            } elseif (preg_match('/^\d{1,9}$/', $brut)) {
                $qte = (int) $brut;
            } else {
                throw new StockException(sprintf(
                    'Quantité invalide pour « %s [%s] » : « %s » (entier positif attendu).',
                    $ligne->getDesignation(), $ligne->getVariante(), $brut
                ));
            }

            $obs = isset($observations[$id]) ? (string) $observations[$id] : $ligne->getObservation();

            if ($qte !== $ligne->getQuantiteComptee() || $obs !== $ligne->getObservation()) {
                if ($qte !== $ligne->getQuantiteComptee()) {
                    $ligne->setComptePar($user)->setDateComptage(new \DateTime());
                }
                $ligne->setQuantiteComptee($qte)->setObservation($obs);
                $modifiees++;
            }
        }

        $this->em->flush();
        return $modifiees;
    }

    public function valider(Inventaire $inv, ?User $user): void
    {
        $this->assertBrouillon($inv);

        $nonComptees = $inv->getNbLignes() - $inv->getNbComptees();
        if ($nonComptees > 0) {
            throw new StockException(sprintf(
                'Validation impossible : %d ligne(s) non comptée(s). Saisissez 0 pour un article absent du magasin.',
                $nonComptees
            ));
        }

        $instant = new \DateTime();
        $this->em->beginTransaction();
        try {
            foreach ($inv->getLignes() as $ligne) {
                $attr    = $ligne->getAttribut();
                $compte  = (int) $ligne->getQuantiteComptee();
                $libelle = sprintf(
                    'Inventaire %s du %s — compté : %d, système : %d, écart : %+d%s',
                    $inv->getNumero(),
                    $inv->getDateInventaire()->format('d/m/Y'),
                    $compte,
                    $ligne->getQuantiteSysteme(),
                    $compte - $ligne->getQuantiteSysteme(),
                    $ligne->getObservation() ? ' — ' . $ligne->getObservation() : ''
                );

                if ($inv->isOuverture()) {
                    // Stock initial : une écriture d'ouverture pour CHAQUE variante (même à 0)
                    $this->stock->journaliserInventaire(
                        $attr, MouvementStock::TYPE_OUVERTURE, $compte, $user, $inv->getNumero(), $libelle, $instant
                    );
                } elseif ($compte !== $this->stock->quantiteDisponible($attr->getArticle(), $attr)) {
                    // Inventaire périodique : seuls les écarts sont journalisés
                    $this->stock->journaliserInventaire(
                        $attr, MouvementStock::TYPE_AJUSTEMENT, $compte, $user, $inv->getNumero(), $libelle, $instant
                    );
                }
            }

            $inv->setStatut(Inventaire::STATUT_VALIDE)
                ->setValidePar($user)
                ->setDateValidation($instant);

            $this->em->flush();
            $this->em->commit();
        } catch (\Throwable $e) {
            $this->em->rollback();
            throw $e;
        }

        $this->etat->oublierOuverture();
    }

    public function annuler(Inventaire $inv, ?User $user, string $motif): void
    {
        $this->assertBrouillon($inv);
        $motif = trim($motif);
        if ($motif === '') {
            throw new StockException('Le motif d\'annulation est obligatoire.');
        }
        $inv->setStatut(Inventaire::STATUT_ANNULE)
            ->setCommentaire(trim(($inv->getCommentaire() ?? '') . "\nAnnulé le " . (new \DateTime())->format('d/m/Y H:i')
                . ' par ' . ($user?->getUserIdentifier() ?? '—') . ' : ' . $motif));
        $this->em->flush();
    }

    private function assertBrouillon(Inventaire $inv): void
    {
        if (!$inv->isBrouillon()) {
            throw new StockException(sprintf('L\'inventaire %s est %s : il ne peut plus être modifié.', $inv->getNumero(), strtolower($inv->getStatut())));
        }
    }
}
