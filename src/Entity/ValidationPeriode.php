<?php

namespace App\Entity;

use App\Repository\ValidationPeriodeRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Circuit de validation d'une période de paie (du 26 au 25) :
 *   comptable « soumet » → coordonnateur « valide » (période verrouillée)
 *                        ou « renvoie » avec un motif (le comptable corrige et resoumet).
 * Un administrateur peut rouvrir une période validée.
 * Une période sans ligne ici est « en cours » : modifiable par le comptable.
 */
#[ORM\Entity(repositoryClass: ValidationPeriodeRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_validation_periode', fields: ['annee', 'mois'])]
class ValidationPeriode
{
    public const SOUMISE  = 'SOUMISE';
    public const VALIDEE  = 'VALIDEE';
    public const RENVOYEE = 'RENVOYEE';
    public const ROUVERTE = 'ROUVERTE';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: 'smallint')]
    private int $mois;

    #[ORM\Column(type: 'smallint')]
    private int $annee;

    #[ORM\Column(length: 10)]
    private string $statut;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $soumiseLe = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $soumisePar = null;

    /** Date et auteur de la dernière décision du coordonnateur (validation ou renvoi) ou de la réouverture. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $decisionLe = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $decisionPar = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $motif = null;

    public function __construct(int $mois, int $annee)
    {
        $this->mois = $mois;
        $this->annee = $annee;
        $this->statut = self::SOUMISE;
    }

    public function getId(): ?int { return $this->id; }
    public function getMois(): int { return $this->mois; }
    public function getAnnee(): int { return $this->annee; }
    public function getStatut(): string { return $this->statut; }
    public function getSoumiseLe(): ?\DateTimeImmutable { return $this->soumiseLe; }
    public function getSoumisePar(): ?User { return $this->soumisePar; }
    public function getDecisionLe(): ?\DateTimeImmutable { return $this->decisionLe; }
    public function getDecisionPar(): ?User { return $this->decisionPar; }
    public function getMotif(): ?string { return $this->motif; }

    /** Soumise ou validée : le comptable ne peut plus rien modifier. */
    public function isVerrouillee(): bool
    {
        return in_array($this->statut, [self::SOUMISE, self::VALIDEE], true);
    }

    public function soumettre(?User $par, \DateTimeImmutable $le): void
    {
        $this->statut = self::SOUMISE;
        $this->soumiseLe = $le;
        $this->soumisePar = $par;
        $this->decisionLe = null;
        $this->decisionPar = null;
        $this->motif = null;
    }

    public function decider(string $statut, ?User $par, \DateTimeImmutable $le, ?string $motif = null): void
    {
        $this->statut = $statut;
        $this->decisionLe = $le;
        $this->decisionPar = $par;
        $this->motif = $motif;
    }
}
