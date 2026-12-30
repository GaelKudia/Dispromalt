<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Une action faite sur une fiche BAT : qui, quoi, quand. Écrite par Bat::tracer(). */
#[ORM\Entity]
class SuiviBat
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Bat::class, inversedBy: 'suivis')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Bat $bat;

    #[ORM\Column(length: 180)]
    private string $action;

    /** Statut de la fiche après l'action. */
    #[ORM\Column(length: 30)]
    private string $statut;

    /** Identifiant copié : la trace reste lisible si le compte est supprimé. */
    #[ORM\Column(length: 180, nullable: true)]
    private ?string $par;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $motif;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $le;

    public function __construct(Bat $bat, string $action, ?User $par, ?string $motif = null)
    {
        $this->bat    = $bat;
        $this->action = $action;
        $this->statut = $bat->getStatut();
        $this->par    = $par?->getUserIdentifier();
        $this->motif  = $motif;
        $this->le     = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getBat(): Bat { return $this->bat; }
    public function getAction(): string { return $this->action; }
    public function getStatut(): string { return $this->statut; }
    public function getPar(): ?string { return $this->par; }
    public function getMotif(): ?string { return $this->motif; }
    public function getLe(): \DateTimeImmutable { return $this->le; }
}
