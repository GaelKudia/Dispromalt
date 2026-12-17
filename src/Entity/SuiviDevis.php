<?php

namespace App\Entity;

use App\Repository\SuiviDevisRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Une étape franchie par un devis : qui l'a fait passer à quel statut, et quand.
 * Écrit automatiquement par App\EventListener\SuiviDevisListener, jamais à la main.
 */
#[ORM\Entity(repositoryClass: SuiviDevisRepository::class)]
class SuiviDevis
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Devis::class, inversedBy: 'suivis')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Devis $devis;

    #[ORM\Column(length: 50)]
    private string $statut;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $par;

    /** Copie de l'identifiant : la trace reste lisible si le compte est supprimé. */
    #[ORM\Column(length: 180, nullable: true)]
    private ?string $parIdentifiant;

    /** Raison donnée en cas de rejet. */
    #[ORM\Column(length: 500, nullable: true)]
    private ?string $motif;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $le;

    public function __construct(Devis $devis, string $statut, ?User $par, ?string $motif = null)
    {
        $this->devis          = $devis;
        $this->statut         = $statut;
        $this->par            = $par;
        $this->parIdentifiant = $par?->getUserIdentifier();
        $this->motif          = $motif;
        $this->le             = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getDevis(): Devis { return $this->devis; }
    public function getStatut(): string { return $this->statut; }
    public function getPar(): ?User { return $this->par; }
    public function getParIdentifiant(): ?string { return $this->parIdentifiant; }
    public function getMotif(): ?string { return $this->motif; }
    public function getLe(): \DateTimeImmutable { return $this->le; }
}
