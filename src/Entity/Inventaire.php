<?php

namespace App\Entity;

use App\Repository\InventaireRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * Inventaire physique (session de comptage).
 *
 *  - OUVERTURE  : fixe le STOCK INITIAL de toutes les variantes ; sa date de validation
 *                 devient le point de départ des fiches de stock (les mouvements antérieurs
 *                 restent consultables en archive mais ne sont plus pris dans les calculs).
 *  - PERIODIQUE : inventaire de contrôle (fin d'année…) ; les écarts deviennent des
 *                 ajustements INVENTAIRE au journal.
 *
 * Tant qu'un inventaire est en BROUILLON, les mouvements de stock sont bloqués.
 */
#[ORM\Entity(repositoryClass: InventaireRepository::class)]
#[ORM\Table(name: 'inventaire')]
#[ORM\Index(columns: ['statut'], name: 'idx_inventaire_statut')]
class Inventaire
{
    public const TYPE_OUVERTURE  = 'OUVERTURE';
    public const TYPE_PERIODIQUE = 'PERIODIQUE';

    public const STATUT_BROUILLON = 'BROUILLON';
    public const STATUT_VALIDE    = 'VALIDE';
    public const STATUT_ANNULE    = 'ANNULE';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 30, unique: true)]
    private string $numero = '';

    #[ORM\Column(length: 20)]
    private string $type = self::TYPE_OUVERTURE;

    #[ORM\Column(length: 20)]
    private string $statut = self::STATUT_BROUILLON;

    /** Date du comptage physique (information du PV). */
    #[ORM\Column(name: 'date_inventaire', type: 'date')]
    private \DateTimeInterface $dateInventaire;

    /** Comptage « en aveugle » : la quantité du système n'est pas montrée aux compteurs. */
    #[ORM\Column(name: 'comptage_aveugle', options: ['default' => true])]
    private bool $comptageAveugle = true;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $commentaire = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $creePar = null;

    #[ORM\Column(name: 'created_at', type: 'datetime')]
    private \DateTimeInterface $createdAt;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $validePar = null;

    /** Instant de validation = point de départ du journal pour un inventaire d'ouverture. */
    #[ORM\Column(name: 'date_validation', type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $dateValidation = null;

    /** @var Collection<int, LigneInventaire> */
    #[ORM\OneToMany(mappedBy: 'inventaire', targetEntity: LigneInventaire::class, cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    private Collection $lignes;

    public function __construct()
    {
        $this->lignes         = new ArrayCollection();
        $this->createdAt      = new \DateTime();
        $this->dateInventaire = new \DateTime('today');
    }

    public function getId(): ?int { return $this->id; }

    public function getNumero(): string { return $this->numero; }
    public function setNumero(string $numero): self { $this->numero = $numero; return $this; }

    public function getType(): string { return $this->type; }
    public function setType(string $type): self { $this->type = $type; return $this; }
    public function isOuverture(): bool { return $this->type === self::TYPE_OUVERTURE; }
    public function getTypeLibelle(): string
    {
        return $this->type === self::TYPE_OUVERTURE ? 'Inventaire d\'ouverture (stock initial)' : 'Inventaire périodique';
    }

    public function getStatut(): string { return $this->statut; }
    public function setStatut(string $statut): self { $this->statut = $statut; return $this; }
    public function isAnnule(): bool { return $this->statut === self::STATUT_ANNULE; }
    public function isBrouillon(): bool { return $this->statut === self::STATUT_BROUILLON; }
    public function isValide(): bool { return $this->statut === self::STATUT_VALIDE; }

    public function getDateInventaire(): \DateTimeInterface { return $this->dateInventaire; }
    public function setDateInventaire(\DateTimeInterface $d): self { $this->dateInventaire = $d; return $this; }

    public function isComptageAveugle(): bool { return $this->comptageAveugle; }
    public function setComptageAveugle(bool $v): self { $this->comptageAveugle = $v; return $this; }

    public function getCommentaire(): ?string { return $this->commentaire; }
    public function setCommentaire(?string $c): self { $this->commentaire = $c; return $this; }

    public function getCreePar(): ?User { return $this->creePar; }
    public function setCreePar(?User $u): self { $this->creePar = $u; return $this; }

    public function getCreatedAt(): \DateTimeInterface { return $this->createdAt; }

    public function getValidePar(): ?User { return $this->validePar; }
    public function setValidePar(?User $u): self { $this->validePar = $u; return $this; }

    public function getDateValidation(): ?\DateTimeInterface { return $this->dateValidation; }
    public function setDateValidation(?\DateTimeInterface $d): self { $this->dateValidation = $d; return $this; }

    /** @return Collection<int, LigneInventaire> */
    public function getLignes(): Collection { return $this->lignes; }

    public function addLigne(LigneInventaire $ligne): self
    {
        if (!$this->lignes->contains($ligne)) {
            $this->lignes->add($ligne);
            $ligne->setInventaire($this);
        }
        return $this;
    }

    public function getNbLignes(): int { return $this->lignes->count(); }

    public function getNbComptees(): int
    {
        return $this->lignes->filter(fn (LigneInventaire $l) => $l->getQuantiteComptee() !== null)->count();
    }

    public function getNbEcarts(): int
    {
        return $this->lignes->filter(fn (LigneInventaire $l) => $l->getEcart() !== null && $l->getEcart() !== 0)->count();
    }

    /** Écart des seules lignes comptées : une ligne pas encore comptée n'est pas un stock à zéro. */
    public function getEcartTotal(): int
    {
        return array_sum($this->lignes->map(fn (LigneInventaire $l) => (int) $l->getEcart())->toArray());
    }

    public function getTotalSysteme(): int
    {
        return array_sum($this->lignes->map(fn (LigneInventaire $l) => $l->getQuantiteSysteme())->toArray());
    }

    public function getTotalCompte(): int
    {
        return array_sum($this->lignes->map(fn (LigneInventaire $l) => (int) $l->getQuantiteComptee())->toArray());
    }
}
