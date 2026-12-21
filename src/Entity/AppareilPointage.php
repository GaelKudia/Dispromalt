<?php

namespace App\Entity;

use App\Repository\AppareilPointageRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Téléphone autorisé à pointer pour un agent, activé par un administrateur.
 *
 * Le téléphone garde un jeton aléatoire dans un cookie ; seule son empreinte SHA-256
 * est en base : une fuite de la base ne permet pas de pointer à la place des agents.
 * Un agent a au plus un téléphone actif ; un téléphone ne pointe que pour un agent.
 */
#[ORM\Entity(repositoryClass: AppareilPointageRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_appareil_jeton', fields: ['empreinteJeton'])]
class AppareilPointage
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Agent::class)]
    #[ORM\JoinColumn(nullable: false)]
    private Agent $agent;

    #[ORM\Column(length: 64)]
    private string $empreinteJeton;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $navigateur = null;

    #[ORM\Column]
    private \DateTimeImmutable $activeLe;

    /** Administrateur qui a généré le code d'activation. */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $activePar = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $revoqueLe = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $revoquePar = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $dernierUsage = null;

    public function __construct(Agent $agent, string $empreinteJeton, ?User $activePar, ?string $navigateur)
    {
        $this->agent = $agent;
        $this->empreinteJeton = $empreinteJeton;
        $this->activePar = $activePar;
        $this->navigateur = $navigateur !== null ? mb_substr($navigateur, 0, 255) : null;
        $this->activeLe = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getAgent(): Agent { return $this->agent; }
    public function getEmpreinteJeton(): string { return $this->empreinteJeton; }
    public function getNavigateur(): ?string { return $this->navigateur; }
    public function getActiveLe(): \DateTimeImmutable { return $this->activeLe; }
    public function getActivePar(): ?User { return $this->activePar; }
    public function getRevoqueLe(): ?\DateTimeImmutable { return $this->revoqueLe; }
    public function getRevoquePar(): ?User { return $this->revoquePar; }
    public function getDernierUsage(): ?\DateTimeImmutable { return $this->dernierUsage; }

    public function isActif(): bool { return $this->revoqueLe === null; }

    public function revoquer(?User $par): void
    {
        if ($this->revoqueLe === null) {
            $this->revoqueLe = new \DateTimeImmutable();
            $this->revoquePar = $par;
        }
    }

    public function marquerUtilise(\DateTimeImmutable $instant): void
    {
        $this->dernierUsage = $instant;
    }
}
