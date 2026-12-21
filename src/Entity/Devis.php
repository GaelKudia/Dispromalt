<?php

namespace App\Entity;

use App\Repository\DevisRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: DevisRepository::class)]
class Devis
{
    // ============================================================
    // WORKFLOW : ÉTAPES DE VALIDATION
    // ============================================================
    public const STATUT_ATTENTE_CHEF            = 'ATTENTE_CHEF_COMPTA';
    public const STATUT_VALIDE_CHEF             = 'VALIDÉ_CHEF_SERVICE';
    public const STATUT_VALIDE_COORDON          = 'VALIDÉ_COORDON';
    public const STATUT_ATTENTE_COMPTA          = 'ATTENTE_COMPTA';
    public const STATUT_ATTENTE_CHEF_COMPTABLE  = 'ATTENTE_CHEF_COMPTABLE';
    public const STATUT_ATTENTE_DIR             = 'ATTENTE_DIRECTEUR';
    public const STATUT_ATTENTE_CAISSE          = 'ATTENTE_CAISSE';
    public const STATUT_ATTENTE_DECAISSEMENT    = 'ATTENTE_DECAISSEMENT';   // 🆕 retour DG → Compta
    public const STATUT_DECAISSE                = 'DECAISSE';
    public const STATUT_REJETE                  = 'REJETE';

    /** Libellés lisibles, les mêmes que les badges de templates/_macros/devis.html.twig. */
    public const STATUTS_LIBELLES = [
        self::STATUT_ATTENTE_CHEF           => 'Chez le chef de service',
        'ATTENTE_TRAITEMENT'                => 'Chez le chef de service',
        self::STATUT_VALIDE_CHEF            => 'Transmis au coordonnateur',
        self::STATUT_VALIDE_COORDON         => 'Transmis à la comptabilité',
        self::STATUT_ATTENTE_COMPTA         => 'Transmis à la comptabilité',
        self::STATUT_ATTENTE_CHEF_COMPTABLE => 'Chez le chef comptable',
        self::STATUT_ATTENTE_DIR            => 'Chez le directeur',
        'ATTENTE_DIRECTION'                 => 'Chez le directeur',
        self::STATUT_ATTENTE_CAISSE         => 'Transmis à la caisse',
        self::STATUT_ATTENTE_DECAISSEMENT   => 'Approuvé — en attente de décaissement',
        self::STATUT_DECAISSE               => 'Décaissé',
        self::STATUT_REJETE                 => 'Rejeté',
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private ?string $description = null;

    #[ORM\Column]
    private ?float $montant = null;

    #[ORM\Column(type: 'decimal', precision: 10, scale: 2, nullable: true)]
    private ?string $montantInitial = null;

    #[ORM\Column]
    private ?\DateTime $createdAt = null;

    #[ORM\Column(length: 255)]
    private ?string $createdBy = null;

    #[ORM\Column(length: 255)]
    private ?string $entete = null;

    #[ORM\Column(length: 50)]
    private ?string $statut = null;

    /**
     * ✅ Default 'USD' : garantit que la notification push ne reçoit jamais
     * un null (sinon "150,00 " avec espace parasite).
     */
    #[ORM\Column(length: 3)]
    private ?string $devise = 'USD';

    #[ORM\Column(type: 'datetime', nullable: true)]
    private ?\DateTime $dateDecaissement = null;

    #[ORM\Column(type: 'date', nullable: true)]
    private ?\DateTimeInterface $dateLimite = null;

    /**
     * ✅ Déplacé ici (avec les autres propriétés) au lieu d'être à la fin
     * de la classe après les getters/setters.
     */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $passageDG = false;

    // ============================================================
    // RELATION VERS L'UTILISATEUR (créateur)
    // ============================================================
        #[ORM\ManyToOne(targetEntity: User::class, inversedBy: 'devis')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $user = null;

    // ============================================================
    // 🆕 TRAÇABILITÉ DU DÉCAISSEMENT
    // ============================================================
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $decaissePar = null;

    #[ORM\Column(type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $dateDecaissementPar = null;

    // ============================================================
    // CONSTRUCTEUR
    // ============================================================
    /**
     * Étapes franchies, de la plus ancienne à la plus récente (voir SuiviDevisListener).
     *
     * @var Collection<int, SuiviDevis>
     */
    #[ORM\OneToMany(mappedBy: 'devis', targetEntity: SuiviDevis::class)]
    #[ORM\OrderBy(['id' => 'ASC'])]
    private Collection $suivis;

    public function __construct()
    {
        $this->suivis    = new ArrayCollection();
        $this->createdAt = new \DateTime();
        $this->statut    = self::STATUT_ATTENTE_CHEF;
        $this->devise    = 'USD';
    }

    // ============================================================
    // GETTERS / SETTERS
    // ============================================================

    public function getId(): ?int { return $this->id; }

    public function getStatutLibelle(): string { return self::STATUTS_LIBELLES[$this->statut] ?? (string) $this->statut; }

    public function getDescription(): ?string { return $this->description; }
    public function setDescription(string $description): static { $this->description = $description; return $this; }

    public function getMontant(): ?float { return $this->montant; }
    public function setMontant(float $montant): static { $this->montant = $montant; return $this; }

    public function getMontantInitial(): ?string { return $this->montantInitial; }
    public function setMontantInitial(?string $montantInitial): self { $this->montantInitial = $montantInitial; return $this; }

    public function getCreatedAt(): ?\DateTime { return $this->createdAt; }
    public function setCreatedAt(\DateTime $createdAt): static { $this->createdAt = $createdAt; return $this; }

    public function getCreatedBy(): ?string { return $this->createdBy; }
    public function setCreatedBy(string $createdBy): static { $this->createdBy = $createdBy; return $this; }

    public function getEntete(): ?string { return $this->entete; }
    public function setEntete(string $entete): static { $this->entete = $entete; return $this; }

    public function getStatut(): ?string { return $this->statut; }
    public function setStatut(string $statut): static { $this->statut = $statut; return $this; }

    public function getDevise(): ?string { return $this->devise; }
    public function setDevise(string $devise): static { $this->devise = $devise; return $this; }

    public function getDateDecaissement(): ?\DateTime { return $this->dateDecaissement; }
    public function setDateDecaissement(?\DateTime $dateDecaissement): static { $this->dateDecaissement = $dateDecaissement; return $this; }

    public function getDateLimite(): ?\DateTimeInterface { return $this->dateLimite; }
    public function setDateLimite(?\DateTimeInterface $dateLimite): static { $this->dateLimite = $dateLimite; return $this; }

    public function getUser(): ?User { return $this->user; }
    public function setUser(?User $user): static { $this->user = $user; return $this; }

    public function getDecaissePar(): ?User { return $this->decaissePar; }
    public function setDecaissePar(?User $decaissePar): static { $this->decaissePar = $decaissePar; return $this; }

    public function getDateDecaissementPar(): ?\DateTimeInterface { return $this->dateDecaissementPar; }
    public function setDateDecaissementPar(?\DateTimeInterface $date): static { $this->dateDecaissementPar = $date; return $this; }

    /** Motif du rejet en cours : non stocké ici, SuiviDevisListener l'enregistre dans le suivi. */
    private ?string $motifRejet = null;

    public function getMotifRejet(): ?string { return $this->motifRejet; }

    public function rejeter(?string $motif = null): static
    {
        $motif            = mb_substr(trim((string) $motif), 0, 500);
        $this->motifRejet = $motif !== '' ? $motif : null;
        $this->statut     = self::STATUT_REJETE;

        return $this;
    }

    /** @return Collection<int, SuiviDevis> */
    public function getSuivis(): Collection { return $this->suivis; }

    public function isPassageDG(): bool { return $this->passageDG; }
    public function setPassageDG(bool $passageDG): static { $this->passageDG = $passageDG; return $this; }

    // ============================================================
    // 🆕 HELPER — formatage montant (réutilisable par le WebPushService)
    // ============================================================
    /**
     * Retourne un montant formaté prêt à l'affichage, ex : "150,00 USD".
     * Ne renvoie jamais "null" ni "150,00 " avec espace parasite.
     */
    public function getMontantFormate(): string
    {
        return number_format((float) ($this->montant ?? 0), 2, ',', ' ')
            . ' ' . ($this->devise ?? 'USD');
    }
}