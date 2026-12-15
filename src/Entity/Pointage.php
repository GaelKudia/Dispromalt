<?php

namespace App\Entity;

use App\Repository\PointageRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Présence d'un agent pour un jour ouvrable donné (une ligne au plus par agent et par jour).
 *
 * L'absence n'est pas stockée : un jour ouvrable passé sans pointage vaut « Absent »
 * (voir PresenceService::statutDuJour). Une ligne A n'existe que si le comptable
 * la saisit explicitement.
 *
 * Les heures sont l'heure murale de Kinshasa (fuseau de PresenceService), jamais celle du téléphone.
 */
#[ORM\Entity(repositoryClass: PointageRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_pointage_agent_jour', fields: ['agent', 'jour'])]
#[ORM\Index(name: 'idx_pointage_jour', fields: ['jour'])]
#[ORM\HasLifecycleCallbacks]
class Pointage
{
    public const PRESENT = 'P';
    public const RETARD  = 'R';
    public const ABSENT  = 'A';
    public const EXCUSE  = 'E';
    public const CONGE   = 'C';
    public const MALADE  = 'M';

    public const STATUTS = [
        self::PRESENT => 'Présent',
        self::RETARD  => 'Retard',
        self::ABSENT  => 'Absent',
        self::EXCUSE  => 'Excusé',
        self::CONGE   => 'Congé',
        self::MALADE  => 'Malade',
    ];

    /** Scan du QR de la borne par le téléphone de l'agent. */
    public const SOURCE_QR = 'QR';
    /** Arrivée enregistrée par la guérite (agent sans smartphone). */
    public const SOURCE_GUERITE = 'GUERITE';
    /** Saisie ou correction par le comptable gestionnaire. */
    public const SOURCE_MANUEL = 'MANUEL';

    public const SOURCES = [self::SOURCE_QR, self::SOURCE_GUERITE, self::SOURCE_MANUEL];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Pas de suppression en cascade : l'historique sert à la paie, un agent qui part est désactivé. */
    #[ORM\ManyToOne(targetEntity: Agent::class)]
    #[ORM\JoinColumn(nullable: false)]
    private Agent $agent;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $jour;

    #[ORM\Column(length: 1)]
    private string $statut;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $heureArrivee = null;

    /** Réservé au futur scan de départ. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $heureDepart = null;

    #[ORM\Column(length: 10)]
    private string $source;

    /** Utilisateur qui a saisi ou modifié en dernier (guérite, comptable) ; null pour un scan QR. */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $saisiPar = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $commentaire = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    public function __construct(Agent $agent, \DateTimeImmutable $jour, string $statut, string $source)
    {
        $this->agent = $agent;
        $this->jour = $jour->setTime(0, 0);
        $this->setStatut($statut);
        $this->setSource($source);
        $this->createdAt = new \DateTimeImmutable();
    }

    #[ORM\PreUpdate]
    public function marquerModifie(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }

    public function getAgent(): Agent { return $this->agent; }

    public function getJour(): \DateTimeImmutable { return $this->jour; }

    public function getStatut(): string { return $this->statut; }
    public function setStatut(string $statut): static
    {
        if (!isset(self::STATUTS[$statut])) {
            throw new \InvalidArgumentException(sprintf('Statut de présence inconnu : « %s ».', $statut));
        }
        $this->statut = $statut;
        return $this;
    }

    public function getLibelleStatut(): string { return self::STATUTS[$this->statut]; }

    public function getHeureArrivee(): ?\DateTimeImmutable { return $this->heureArrivee; }
    public function setHeureArrivee(?\DateTimeImmutable $heure): static { $this->heureArrivee = $heure; return $this; }

    public function getHeureDepart(): ?\DateTimeImmutable { return $this->heureDepart; }
    public function setHeureDepart(?\DateTimeImmutable $heure): static { $this->heureDepart = $heure; return $this; }

    public function getSource(): string { return $this->source; }
    public function setSource(string $source): static
    {
        if (!in_array($source, self::SOURCES, true)) {
            throw new \InvalidArgumentException(sprintf('Source de pointage inconnue : « %s ».', $source));
        }
        $this->source = $source;
        return $this;
    }

    public function getSaisiPar(): ?User { return $this->saisiPar; }
    public function setSaisiPar(?User $user): static { $this->saisiPar = $user; return $this; }

    public function getCommentaire(): ?string { return $this->commentaire; }
    public function setCommentaire(?string $commentaire): static { $this->commentaire = $commentaire; return $this; }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): ?\DateTimeImmutable { return $this->updatedAt; }
}
