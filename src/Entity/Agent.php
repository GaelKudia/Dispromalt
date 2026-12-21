<?php

namespace App\Entity;

use App\Repository\AgentRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Membre du personnel suivi par la gestion des présences.
 *
 * Distinct de User : la plupart des agents (chauffeurs, gardiens, afficheurs…)
 * n'ont pas de compte dans l'application. Le lien vers un User est facultatif.
 */
#[ORM\Entity(repositoryClass: AgentRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_agent_matricule', fields: ['matricule'])]
#[ORM\Index(name: 'idx_agent_actif', fields: ['actif'])]
class Agent
{
    /** Pointe lui-même en scannant le QR de la borne avec son téléphone. */
    public const MODE_SMARTPHONE = 'SMARTPHONE';
    /** Sans smartphone : pointé par la guérite à son passage à la direction. */
    public const MODE_GUERITE = 'GUERITE';
    /** Site distant : pointé à la main par le comptable gestionnaire. */
    public const MODE_MANUEL = 'MANUEL';

    public const MODES = [self::MODE_SMARTPHONE, self::MODE_GUERITE, self::MODE_MANUEL];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 150)]
    private string $nom;

    #[ORM\Column(length: 30)]
    private string $matricule;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $fonction = null;

    #[ORM\ManyToOne(targetEntity: Service::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Service $service = null;

    /** Compte applicatif de l'agent, s'il en a un. */
    #[ORM\OneToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, unique: true, onDelete: 'SET NULL')]
    private ?User $user = null;

    #[ORM\Column(length: 20, options: ['default' => self::MODE_SMARTPHONE])]
    private string $modePointage = self::MODE_SMARTPHONE;

    #[ORM\Column(options: ['default' => true])]
    private bool $actif = true;

    /** Salaire mensuel en USD (base du net de la période). Visible du seul comptable gestionnaire. */
    #[ORM\Column(type: 'decimal', precision: 10, scale: 2, nullable: true)]
    private ?string $salaireMensuel = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(string $nom, string $matricule)
    {
        $this->setNom($nom);
        $this->setMatricule($matricule);
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }

    public function getNom(): string { return $this->nom; }
    public function setNom(string $nom): static
    {
        $nom = trim($nom);
        if ($nom === '') {
            throw new \InvalidArgumentException('Le nom de l\'agent est obligatoire.');
        }
        $this->nom = $nom;
        return $this;
    }

    public function getMatricule(): string { return $this->matricule; }
    public function setMatricule(string $matricule): static
    {
        $matricule = trim($matricule);
        if ($matricule === '') {
            throw new \InvalidArgumentException('Le matricule de l\'agent est obligatoire.');
        }
        $this->matricule = $matricule;
        return $this;
    }

    public function getFonction(): ?string { return $this->fonction; }
    public function setFonction(?string $fonction): static { $this->fonction = $fonction; return $this; }

    public function getService(): ?Service { return $this->service; }
    public function setService(?Service $service): static { $this->service = $service; return $this; }

    public function getUser(): ?User { return $this->user; }
    public function setUser(?User $user): static { $this->user = $user; return $this; }

    public function getModePointage(): string { return $this->modePointage; }
    public function setModePointage(string $mode): static
    {
        if (!in_array($mode, self::MODES, true)) {
            throw new \InvalidArgumentException(sprintf('Mode de pointage inconnu : « %s ».', $mode));
        }
        $this->modePointage = $mode;
        return $this;
    }

    public function isActif(): bool { return $this->actif; }
    public function setActif(bool $actif): static { $this->actif = $actif; return $this; }

    public function getSalaireMensuel(): ?string { return $this->salaireMensuel; }
    public function setSalaireMensuel(?string $salaire): static
    {
        if ($salaire !== null && (!is_numeric($salaire) || (float) $salaire < 0)) {
            throw new \InvalidArgumentException('Salaire invalide.');
        }
        $this->salaireMensuel = $salaire !== null ? number_format((float) $salaire, 2, '.', '') : null;
        return $this;
    }

    /** Salaire en centimes (0 si non renseigné), pour des calculs sans erreur d'arrondi. */
    public function getSalaireCentimes(): int
    {
        return $this->salaireMensuel !== null ? (int) round((float) $this->salaireMensuel * 100) : 0;
    }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    /** Premier jour suivi : avant, un jour sans pointage n'est pas compté absent. */
    public function getDebutSuivi(): string { return $this->createdAt->format('Y-m-d'); }
}
