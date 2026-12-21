<?php

namespace App\Entity;

use App\Repository\ModificationPointageRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Journal des corrections faites par le comptable dans la grille.
 * Les pointages touchent à la paie : chaque changement de statut garde l'ancien et le nouveau.
 * Statut null = case vide (aucun pointage enregistré).
 */
#[ORM\Entity(repositoryClass: ModificationPointageRepository::class)]
#[ORM\Index(name: 'idx_modif_pointage_jour', fields: ['jour'])]
class ModificationPointage
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Agent::class)]
    #[ORM\JoinColumn(nullable: false)]
    private Agent $agent;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $jour;

    #[ORM\Column(length: 1, nullable: true)]
    private ?string $ancienStatut;

    #[ORM\Column(length: 1, nullable: true)]
    private ?string $nouveauStatut;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $par;

    #[ORM\Column]
    private \DateTimeImmutable $le;

    public function __construct(Agent $agent, \DateTimeImmutable $jour, ?string $ancienStatut, ?string $nouveauStatut, ?User $par)
    {
        $this->agent = $agent;
        $this->jour = $jour->setTime(0, 0);
        $this->ancienStatut = $ancienStatut;
        $this->nouveauStatut = $nouveauStatut;
        $this->par = $par;
        $this->le = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getAgent(): Agent { return $this->agent; }
    public function getJour(): \DateTimeImmutable { return $this->jour; }
    public function getAncienStatut(): ?string { return $this->ancienStatut; }
    public function getNouveauStatut(): ?string { return $this->nouveauStatut; }
    public function getPar(): ?User { return $this->par; }
    public function getLe(): \DateTimeImmutable { return $this->le; }
}
