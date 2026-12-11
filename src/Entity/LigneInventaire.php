<?php

namespace App\Entity;

use App\Repository\LigneInventaireRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Une ligne de la feuille de comptage : une variante d'article.
 * La désignation et la catégorie sont figées à la création pour que le PV
 * reste lisible même si l'article est renommé ensuite.
 */
#[ORM\Entity(repositoryClass: LigneInventaireRepository::class)]
#[ORM\Table(name: 'ligne_inventaire')]
#[ORM\UniqueConstraint(name: 'uniq_ligne_inventaire_attribut', columns: ['inventaire_id', 'attribut_id'])]
class LigneInventaire
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Inventaire::class, inversedBy: 'lignes')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Inventaire $inventaire = null;

    /** Pas de suppression en cascade : une variante inventoriée ne doit pas disparaître de l'historique. */
    #[ORM\ManyToOne(targetEntity: ArticleAttribut::class)]
    #[ORM\JoinColumn(nullable: false)]
    private ?ArticleAttribut $attribut = null;

    #[ORM\Column]
    private int $position = 0;

    #[ORM\Column(length: 255)]
    private string $designation = '';

    #[ORM\Column(length: 255)]
    private string $variante = '';

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $categorie = null;

    /** Quantité du système au moment de l'ouverture de la session. */
    #[ORM\Column(name: 'quantite_systeme')]
    private int $quantiteSysteme = 0;

    /** Quantité physiquement comptée (null = pas encore comptée). */
    #[ORM\Column(name: 'quantite_comptee', nullable: true)]
    private ?int $quantiteComptee = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $observation = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $comptePar = null;

    #[ORM\Column(name: 'date_comptage', type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $dateComptage = null;

    public function getId(): ?int { return $this->id; }

    public function getInventaire(): ?Inventaire { return $this->inventaire; }
    public function setInventaire(?Inventaire $i): self { $this->inventaire = $i; return $this; }

    public function getAttribut(): ?ArticleAttribut { return $this->attribut; }
    public function setAttribut(ArticleAttribut $a): self { $this->attribut = $a; return $this; }

    public function getPosition(): int { return $this->position; }
    public function setPosition(int $p): self { $this->position = $p; return $this; }

    public function getDesignation(): string { return $this->designation; }
    public function setDesignation(string $d): self { $this->designation = mb_substr($d, 0, 255); return $this; }

    public function getVariante(): string { return $this->variante; }
    public function setVariante(string $v): self { $this->variante = mb_substr($v, 0, 255); return $this; }

    public function getCategorie(): ?string { return $this->categorie; }
    public function setCategorie(?string $c): self { $this->categorie = $c !== null ? mb_substr($c, 0, 255) : null; return $this; }

    public function getQuantiteSysteme(): int { return $this->quantiteSysteme; }
    public function setQuantiteSysteme(int $q): self { $this->quantiteSysteme = $q; return $this; }

    public function getQuantiteComptee(): ?int { return $this->quantiteComptee; }
    public function setQuantiteComptee(?int $q): self { $this->quantiteComptee = $q; return $this; }

    /** Écart = compté − système (null tant que la ligne n'est pas comptée). */
    public function getEcart(): ?int
    {
        return $this->quantiteComptee === null ? null : $this->quantiteComptee - $this->quantiteSysteme;
    }

    public function getObservation(): ?string { return $this->observation; }
    public function setObservation(?string $o): self { $this->observation = $o !== null && trim($o) !== '' ? mb_substr(trim($o), 0, 255) : null; return $this; }

    public function getComptePar(): ?User { return $this->comptePar; }
    public function setComptePar(?User $u): self { $this->comptePar = $u; return $this; }

    public function getDateComptage(): ?\DateTimeInterface { return $this->dateComptage; }
    public function setDateComptage(?\DateTimeInterface $d): self { $this->dateComptage = $d; return $this; }
}
