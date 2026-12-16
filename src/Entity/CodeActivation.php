<?php

namespace App\Entity;

use App\Repository\CodeActivationRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Code d'activation de téléphone : généré par un administrateur pour un agent,
 * affiché en QR code, valable quelques minutes et une seule fois.
 * Seule l'empreinte SHA-256 du code est en base.
 */
#[ORM\Entity(repositoryClass: CodeActivationRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_code_activation_empreinte', fields: ['empreinteCode'])]
class CodeActivation
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Agent::class)]
    #[ORM\JoinColumn(nullable: false)]
    private Agent $agent;

    #[ORM\Column(length: 64)]
    private string $empreinteCode;

    #[ORM\Column]
    private \DateTimeImmutable $creeLe;

    #[ORM\Column]
    private \DateTimeImmutable $expireLe;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $creePar = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $utiliseLe = null;

    /** Rendu caduc par un code plus récent pour le même agent. */
    #[ORM\Column(options: ['default' => false])]
    private bool $annule = false;

    public function __construct(Agent $agent, string $empreinteCode, \DateTimeImmutable $creeLe, \DateTimeImmutable $expireLe, ?User $creePar)
    {
        $this->agent = $agent;
        $this->empreinteCode = $empreinteCode;
        $this->creeLe = $creeLe;
        $this->expireLe = $expireLe;
        $this->creePar = $creePar;
    }

    public function getId(): ?int { return $this->id; }
    public function getAgent(): Agent { return $this->agent; }
    public function getCreeLe(): \DateTimeImmutable { return $this->creeLe; }
    public function getExpireLe(): \DateTimeImmutable { return $this->expireLe; }
    public function getCreePar(): ?User { return $this->creePar; }
    public function getUtiliseLe(): ?\DateTimeImmutable { return $this->utiliseLe; }
    public function isAnnule(): bool { return $this->annule; }

    public function estUtilisable(\DateTimeImmutable $maintenant): bool
    {
        return $this->utiliseLe === null && !$this->annule && $maintenant < $this->expireLe;
    }

    public function marquerUtilise(\DateTimeImmutable $instant): void { $this->utiliseLe = $instant; }
    public function annuler(): void { $this->annule = true; }
}
