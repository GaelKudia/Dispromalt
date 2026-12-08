<?php

namespace App\Entity;

use App\Repository\MouvementStockRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: MouvementStockRepository::class)]
#[ORM\Table(name: 'mouvement_stock')]
#[ORM\Index(columns: ['date_mouvement'], name: 'idx_mvt_stock_date')]
#[ORM\Index(columns: ['type'], name: 'idx_mvt_stock_type')]
#[ORM\Index(columns: ['article_id'], name: 'idx_mvt_stock_article')]
#[ORM\Index(columns: ['attribut_id'], name: 'idx_mvt_stock_attribut')]
#[ORM\Index(columns: ['effectue_par_id'], name: 'idx_mvt_stock_user')]
class MouvementStock
{
    public const TYPE_ENTREE     = 'ENTREE';
    public const TYPE_SORTIE     = 'SORTIE';
    public const TYPE_AJUSTEMENT = 'AJUSTEMENT';
    /** Stock initial fixé par un inventaire d'ouverture (quantite = stock compté, avant = ancien stock système). */
    public const TYPE_OUVERTURE  = 'OUVERTURE';

    public const MOTIF_REAPPRO          = 'REAPPRO';
    public const MOTIF_DEMANDE          = 'DEMANDE';
    public const MOTIF_LIVRAISON        = 'LIVRAISON';
    public const MOTIF_RETOUR           = 'RETOUR';
    public const MOTIF_INVENTAIRE       = 'INVENTAIRE';
    public const MOTIF_SAISIE_INITIALE  = 'SAISIE_INITIALE';
    public const MOTIF_CORRECTION       = 'CORRECTION';

    public const TYPES_LIBELLES = [
        self::TYPE_OUVERTURE  => 'Stock initial',
        self::TYPE_ENTREE     => 'Entrée',
        self::TYPE_SORTIE     => 'Sortie',
        self::TYPE_AJUSTEMENT => 'Ajustement',
    ];

    public const MOTIFS_LIBELLES = [
        self::MOTIF_REAPPRO         => 'Réapprovisionnement',
        self::MOTIF_DEMANDE         => 'Sortie sur demande',
        self::MOTIF_LIVRAISON       => 'Livraison',
        self::MOTIF_RETOUR          => 'Retour',
        self::MOTIF_INVENTAIRE      => 'Inventaire',
        self::MOTIF_SAISIE_INITIALE => 'Saisie initiale',
        self::MOTIF_CORRECTION      => 'Correction',
    ];

    public function getTypeLibelle(): string { return self::TYPES_LIBELLES[$this->type] ?? $this->type; }
    public function getMotifLibelle(): string { return self::MOTIFS_LIBELLES[$this->motif] ?? $this->motif; }

    /** Variation signée de la quantité en stock produite par ce mouvement. */
    public function getVariation(): int { return $this->quantiteApres - $this->quantiteAvant; }

    /** N° de pièce lisible, stable : MVT-000123. */
    public function getNumeroPiece(): string { return 'MVT-' . str_pad((string) $this->id, 6, '0', STR_PAD_LEFT); }

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Article::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Article $article = null;

    #[ORM\ManyToOne(targetEntity: ArticleAttribut::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ArticleAttribut $attribut = null;

    #[ORM\Column(length: 20)]
    private string $type = self::TYPE_ENTREE;

    #[ORM\Column(length: 30)]
    private string $motif = self::MOTIF_REAPPRO;

    #[ORM\Column]
    private int $quantite = 0;

    #[ORM\Column(name: 'quantite_avant')]
    private int $quantiteAvant = 0;

    #[ORM\Column(name: 'quantite_apres')]
    private int $quantiteApres = 0;

    #[ORM\Column(name: 'date_mouvement', type: 'datetime')]
    private \DateTimeInterface $dateMouvement;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $effectuePar = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $reference = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $commentaire = null;

    public function __construct()
    {
        $this->dateMouvement = new \DateTime();
    }

    public function getId(): ?int { return $this->id; }

    public function getArticle(): ?Article { return $this->article; }
    public function setArticle(?Article $a): self { $this->article = $a; return $this; }

    public function getAttribut(): ?ArticleAttribut { return $this->attribut; }
    public function setAttribut(?ArticleAttribut $a): self { $this->attribut = $a; return $this; }

    public function getType(): string { return $this->type; }
    public function setType(string $t): self { $this->type = $t; return $this; }

    public function getMotif(): string { return $this->motif; }
    public function setMotif(string $m): self { $this->motif = $m; return $this; }

    public function getQuantite(): int { return $this->quantite; }
    public function setQuantite(int $q): self { $this->quantite = $q; return $this; }

    public function getQuantiteAvant(): int { return $this->quantiteAvant; }
    public function setQuantiteAvant(int $q): self { $this->quantiteAvant = $q; return $this; }

    public function getQuantiteApres(): int { return $this->quantiteApres; }
    public function setQuantiteApres(int $q): self { $this->quantiteApres = $q; return $this; }

    public function getDateMouvement(): \DateTimeInterface { return $this->dateMouvement; }
    public function setDateMouvement(\DateTimeInterface $d): self { $this->dateMouvement = $d; return $this; }

    public function getEffectuePar(): ?User { return $this->effectuePar; }
    public function setEffectuePar(?User $u): self { $this->effectuePar = $u; return $this; }

    public function getReference(): ?string { return $this->reference; }
    public function setReference(?string $r): self { $this->reference = $r; return $this; }

    public function getCommentaire(): ?string { return $this->commentaire; }
    public function setCommentaire(?string $c): self { $this->commentaire = $c; return $this; }
}
