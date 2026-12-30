<?php

namespace App\Entity;

use App\Repository\BatRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Fiche de suivi d'une impression (« BAT ») : une commande, et ses versions de visuels (BatVisuel).
 * Le statut ne change que par App\Service\Bat\CircuitBat, qui contrôle l'étape et les droits.
 */
#[ORM\Entity(repositoryClass: BatRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_bat_numero', columns: ['annee', 'sequence'])]
#[ORM\Index(name: 'idx_bat_statut', columns: ['statut'])]
class Bat
{
    /** Trace d'une reprise par l'infographie (voir CircuitBat::reprendre). */
    public const TRACE_REPRISE = 'Repris par l\'infographie pour modification';

    public const STATUT_A_TRAITER          = 'A_TRAITER';
    public const STATUT_EN_COURS           = 'EN_COURS';
    public const STATUT_ATTENTE_CHEF       = 'ATTENTE_CHEF_INFOGRAPHIE';
    public const STATUT_ATTENTE_CLIENT     = 'ATTENTE_CLIENT';
    public const STATUT_ATTENTE_COORDON    = 'ATTENTE_COORDON';
    public const STATUT_ATTENTE_COMPTA     = 'ATTENTE_COMPTA';
    public const STATUT_ATTENTE_IMPRESSION = 'ATTENTE_IMPRESSION';
    public const STATUT_ATTENTE_LIVRAISON  = 'ATTENTE_LIVRAISON';
    public const STATUT_LIVRE              = 'LIVRE';
    public const STATUT_ANNULE             = 'ANNULE';

    /** Dans l'ordre du circuit. */
    public const STATUTS_LIBELLES = [
        self::STATUT_A_TRAITER          => 'À prendre par l\'infographie',
        self::STATUT_EN_COURS           => 'Visuel en préparation',
        self::STATUT_ATTENTE_CHEF       => 'Contrôle du chef infographie',
        self::STATUT_ATTENTE_CLIENT     => 'Accord du client attendu',
        self::STATUT_ATTENTE_COORDON    => 'Certification du coordonnateur',
        self::STATUT_ATTENTE_COMPTA     => 'Visa de la comptabilité',
        self::STATUT_ATTENTE_IMPRESSION => 'Bon pour impression',
        self::STATUT_ATTENTE_LIVRAISON  => 'Imprimé, à livrer par Déco-Pub',
        self::STATUT_LIVRE              => 'Livré',
        self::STATUT_ANNULE             => 'Annulé',
    ];

    /** Les 8 étapes affichées à l'écran (liste et fiche), dans l'ordre du circuit. */
    public const ETAPES = [
        self::STATUT_A_TRAITER          => 'Commande',
        self::STATUT_EN_COURS           => 'Visuel',
        self::STATUT_ATTENTE_CHEF       => 'Chef infographie',
        self::STATUT_ATTENTE_CLIENT     => 'Client',
        self::STATUT_ATTENTE_COORDON    => 'Coordon',
        self::STATUT_ATTENTE_COMPTA     => 'Comptabilité',
        self::STATUT_ATTENTE_IMPRESSION => 'Impression',
        self::STATUT_ATTENTE_LIVRAISON  => 'Livraison',
    ];

    public const MEDIA_AUTRE = 'AUTRE';
    public const MEDIAS = [
        'VINYL'           => 'Vinyl',
        'BLACK_WHITE'     => 'Black & white',
        'BACK_LIGHT'      => 'Back light',
        'MESH'            => 'Mesh',
        'FRONTLIT'        => 'Frontlit',
        'ONE_WAY'         => 'One way vision',
        self::MEDIA_AUTRE => 'Autre',
    ];

    public const FINISSAGES = ['DECO_PUB' => 'Déco-Pub', 'A_LIVRER' => 'À livrer'];

    public const TRAVAUX = [
        'BAT' => 'BAT', 'RETOUCHE' => 'Retouche', 'CONCEPTION' => 'Conception', 'AUTRE' => 'Autre',
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $annee = 0;

    #[ORM\Column]
    private int $sequence = 0;

    #[ORM\Column(length: 30)]
    private string $statut = self::STATUT_A_TRAITER;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $commercial = null;

    /** Copie de l'identifiant : la fiche reste lisible si le compte est supprimé. */
    #[ORM\Column(length: 180)]
    private string $commercialNom = '';

    #[ORM\Column(length: 180)]
    #[Assert\NotBlank(message: 'Indiquez le client ou la société.')]
    #[Assert\Length(max: 180)]
    private ?string $client = null;

    #[ORM\Column(length: 180)]
    #[Assert\NotBlank(message: 'Indiquez le contact du client.')]
    #[Assert\Length(max: 180)]
    private ?string $contactClient = null;

    #[ORM\Column(length: 60)]
    #[Assert\NotBlank(message: 'Indiquez le numéro de facture.')]
    #[Assert\Length(max: 60)]
    private ?string $numeroFacture = null;

    #[ORM\Column(length: 60, nullable: true)]
    #[Assert\Length(max: 60)]
    private ?string $bonCommande = null;

    #[ORM\Column(length: 180, nullable: true)]
    #[Assert\Length(max: 180)]
    private ?string $campagne = null;

    #[ORM\Column(length: 100)]
    #[Assert\NotBlank(message: 'Indiquez la taille.')]
    #[Assert\Length(max: 100)]
    private ?string $taille = null;

    #[ORM\Column]
    #[Assert\NotNull(message: 'Indiquez la quantité.')]
    #[Assert\Range(min: 1, max: 1000000, notInRangeMessage: 'La quantité doit être au moins 1.')]
    private ?int $quantite = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    #[Assert\NotNull(message: 'Indiquez le délai de livraison.')]
    private ?\DateTimeImmutable $dateLivraison = null;

    #[ORM\Column(length: 20)]
    #[Assert\NotNull(message: 'Choisissez le média.')]
    private ?string $media = null;

    #[ORM\Column(length: 100, nullable: true)]
    #[Assert\Length(max: 100)]
    private ?string $mediaAutre = null;

    #[ORM\Column(length: 20)]
    #[Assert\NotNull(message: 'Choisissez le finissage.')]
    private ?string $finissage = null;

    /** Bâche à souder. Null seulement tant que le formulaire n'est pas rempli : la réponse est obligatoire. */
    #[ORM\Column]
    #[Assert\NotNull(message: 'Précisez si la bâche doit être soudée.')]
    private ?bool $soudure = null;

    #[ORM\Column(length: 1000, nullable: true)]
    #[Assert\Length(max: 1000)]
    private ?string $instructions = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $infographe = null;

    /** Atelier d'impression choisi par le coordonnateur (ex. Digital 1), sous-service du Numérique. */
    #[ORM\ManyToOne(targetEntity: Service::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Service $atelier = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $infographeNom = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $infographieDebut = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $infographieFin = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $travail = null;

    /** Raison du dernier renvoi, effacée quand un nouveau visuel est déposé. */
    #[ORM\Column(length: 500, nullable: true)]
    private ?string $motifRejet = null;

    /** @var Collection<int, BatVisuel> */
    #[ORM\OneToMany(targetEntity: BatVisuel::class, mappedBy: 'bat', cascade: ['persist'])]
    #[ORM\OrderBy(['version' => 'DESC'])]
    private Collection $visuels;

    /** @var Collection<int, SuiviBat> */
    #[ORM\OneToMany(targetEntity: SuiviBat::class, mappedBy: 'bat', cascade: ['persist'])]
    #[ORM\OrderBy(['id' => 'ASC'])]
    private Collection $suivis;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->visuels   = new ArrayCollection();
        $this->suivis    = new ArrayCollection();
    }

    #[Assert\Callback]
    public function verifierMediaAutre(ExecutionContextInterface $contexte): void
    {
        if ($this->media === self::MEDIA_AUTRE && trim((string) $this->mediaAutre) === '') {
            $contexte->buildViolation('Précisez le média.')->atPath('mediaAutre')->addViolation();
        }
    }

    /** Numéro au format de la fiche papier : 306/026. */
    public function getNumero(): string
    {
        return sprintf('%03d/%03d', $this->sequence, $this->annee % 1000);
    }

    public function numeroter(int $annee, int $sequence): void
    {
        $this->annee    = $annee;
        $this->sequence = $sequence;
    }

    /** Version en vigueur : la dernière envoyée par l'infographie (celle que le client valide et qu'on imprime). */
    public function getVisuel(): ?BatVisuel
    {
        return $this->derniere(static fn (BatVisuel $v) => $v->isEnvoye());
    }

    /** Version en préparation chez l'infographie, pas encore envoyée. */
    public function getBrouillon(): ?BatVisuel
    {
        return $this->derniere(static fn (BatVisuel $v) => !$v->isEnvoye());
    }

    public function getDerniereVersion(): int
    {
        return $this->derniere(static fn () => true)?->getVersion() ?? 0;
    }

    /** Le lien envoyé au client vaut pour la version en vigueur, tant que la fiche attend son accord. */
    public function lienClientOuvert(BatVisuel $visuel): bool
    {
        return $this->statut === self::STATUT_ATTENTE_CLIENT && $this->getVisuel() === $visuel && $visuel->isLienActif();
    }

    /** @return list<BatVisuel> versions envoyées avant celle en vigueur, de la plus récente à la plus ancienne */
    public function getAnciennesVersions(): array
    {
        $enVigueur = $this->getVisuel();
        $anciennes = array_filter($this->visuels->toArray(), static fn (BatVisuel $v) => $v->isEnvoye() && $v !== $enVigueur);
        usort($anciennes, static fn (BatVisuel $a, BatVisuel $b) => $b->getVersion() <=> $a->getVersion());

        return $anciennes;
    }

    private function derniere(callable $filtre): ?BatVisuel
    {
        $dernier = null;
        foreach ($this->visuels as $visuel) {
            if ($filtre($visuel) && ($dernier === null || $visuel->getVersion() > $dernier->getVersion())) {
                $dernier = $visuel;
            }
        }

        return $dernier;
    }

    public function ajouterVisuel(BatVisuel $visuel): void
    {
        $this->visuels->add($visuel);
    }

    /** Réservé à CircuitBat : change l'étape et écrit la trace en même temps. */
    public function passerA(string $statut, ?User $par, string $action, ?string $motif = null): void
    {
        $this->statut = $statut;
        $this->tracer($par, $action, $motif);
    }

    public function tracer(?User $par, string $action, ?string $motif = null): void
    {
        $this->suivis->add(new SuiviBat($this, $action, $par, $motif));
    }

    /** Étapes dont l'arrivée vaut visa sur la fiche papier : statut atteint => case. */
    private const VISAS = [
        self::STATUT_ATTENTE_CLIENT     => 'infographie',
        self::STATUT_ATTENTE_COMPTA     => 'certification',
        self::STATUT_ATTENTE_IMPRESSION => 'comptabilite',
        self::STATUT_ATTENTE_LIVRAISON  => 'impression',
        self::STATUT_LIVRE              => 'livraison',
    ];

    /**
     * Visas en vigueur, pour la fiche imprimée : qui a franchi chaque étape, et quand.
     * Un retour à l'infographie les efface tous, comme un nouveau visuel repasse tout le circuit.
     *
     * @return array<string, SuiviBat|null>
     */
    public function getVisas(): array
    {
        $visas = array_fill_keys(self::VISAS, null);
        foreach ($this->suivis as $suivi) { // dans l'ordre des actions (OrderBy id)
            if ($suivi->getStatut() === self::STATUT_EN_COURS) {
                $visas = array_fill_keys(self::VISAS, null);
            }
            // La première trace à une étape est le visa ; les suivantes (modification, problème signalé) non.
            $case = self::VISAS[$suivi->getStatut()] ?? null;
            if ($case !== null && $visas[$case] === null) {
                $visas[$case] = $suivi;
            }
        }

        return $visas;
    }

    /** Le visa de la comptabilité vaut « Bon pour impression ». */
    public function isBonPourImpression(): bool
    {
        return in_array($this->statut, [self::STATUT_ATTENTE_IMPRESSION, self::STATUT_ATTENTE_LIVRAISON, self::STATUT_LIVRE], true);
    }

    /** Rang de l'étape en cours, de 1 à 8 ; null si la fiche est livrée ou annulée. */
    public function getRangEtape(): ?int
    {
        $rang = array_search($this->statut, array_keys(self::ETAPES), true);

        return $rang === false ? null : $rang + 1;
    }

    /** Qui doit agir pour que la fiche avance ; null si elle est livrée ou annulée. */
    public function getResponsableEtape(): ?string
    {
        return match ($this->statut) {
            self::STATUT_A_TRAITER          => 'Infographie',
            self::STATUT_EN_COURS           => $this->infographeNom !== null ? 'Infographie (' . $this->infographeNom . ')' : 'Infographie',
            self::STATUT_ATTENTE_CHEF       => 'Chef infographie',
            self::STATUT_ATTENTE_CLIENT     => 'Commercial, avec le client',
            self::STATUT_ATTENTE_COORDON    => 'Coordonnateur',
            self::STATUT_ATTENTE_COMPTA     => 'Comptabilité',
            self::STATUT_ATTENTE_IMPRESSION => $this->atelier?->getNom() ?? 'Numérique',
            self::STATUT_ATTENTE_LIVRAISON  => 'Déco-Pub',
            default                         => null,
        };
    }

    /** Date d'arrivée à l'étape en cours : la première des dernières traces qui portent ce statut. */
    public function getEtapeDepuis(): \DateTimeImmutable
    {
        $depuis = $this->createdAt;
        foreach (array_reverse($this->suivis->toArray()) as $suivi) {
            if ($suivi->getStatut() !== $this->statut) {
                break;
            }
            $depuis = $suivi->getLe();
        }

        return $depuis;
    }

    public function getStatutLibelle(): string
    {
        return self::STATUTS_LIBELLES[$this->statut] ?? $this->statut;
    }

    public function getMediaLibelle(): string
    {
        return $this->media === self::MEDIA_AUTRE ? (string) $this->mediaAutre : (self::MEDIAS[$this->media] ?? '');
    }

    public function getFinissageLibelle(): string
    {
        return self::FINISSAGES[$this->finissage] ?? '';
    }

    public function getTravailLibelle(): string
    {
        return self::TRAVAUX[$this->travail] ?? '';
    }

    public function getId(): ?int { return $this->id; }
    public function getStatut(): string { return $this->statut; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getCommercial(): ?User { return $this->commercial; }
    public function getCommercialNom(): string { return $this->commercialNom; }

    public function setCommercial(User $commercial): static
    {
        $this->commercial    = $commercial;
        $this->commercialNom = $commercial->getUserIdentifier();

        return $this;
    }

    public function getClient(): ?string { return $this->client; }
    public function setClient(?string $client): static { $this->client = $client; return $this; }
    public function getContactClient(): ?string { return $this->contactClient; }
    public function setContactClient(?string $contact): static { $this->contactClient = $contact; return $this; }
    public function getNumeroFacture(): ?string { return $this->numeroFacture; }
    public function setNumeroFacture(?string $numero): static { $this->numeroFacture = $numero; return $this; }
    public function getBonCommande(): ?string { return $this->bonCommande; }
    public function setBonCommande(?string $bon): static { $this->bonCommande = $bon; return $this; }
    public function getCampagne(): ?string { return $this->campagne; }
    public function setCampagne(?string $campagne): static { $this->campagne = $campagne; return $this; }
    public function getTaille(): ?string { return $this->taille; }
    public function setTaille(?string $taille): static { $this->taille = $taille; return $this; }
    public function getQuantite(): ?int { return $this->quantite; }
    public function setQuantite(?int $quantite): static { $this->quantite = $quantite; return $this; }
    public function getDateLivraison(): ?\DateTimeImmutable { return $this->dateLivraison; }
    public function setDateLivraison(?\DateTimeImmutable $date): static { $this->dateLivraison = $date; return $this; }
    public function getMedia(): ?string { return $this->media; }
    public function setMedia(?string $media): static { $this->media = $media; return $this; }
    public function getMediaAutre(): ?string { return $this->mediaAutre; }
    public function setMediaAutre(?string $media): static { $this->mediaAutre = $media; return $this; }
    public function getFinissage(): ?string { return $this->finissage; }
    public function setFinissage(?string $finissage): static { $this->finissage = $finissage; return $this; }
    public function isSoudure(): ?bool { return $this->soudure; }
    public function setSoudure(?bool $soudure): static { $this->soudure = $soudure; return $this; }
    public function getInstructions(): ?string { return $this->instructions; }
    public function setInstructions(?string $instructions): static { $this->instructions = $instructions; return $this; }
    public function getInfographe(): ?User { return $this->infographe; }
    public function getAtelier(): ?Service { return $this->atelier; }
    /** Réservé à CircuitBat. */
    public function setAtelier(?Service $atelier): void { $this->atelier = $atelier; }
    public function getInfographeNom(): ?string { return $this->infographeNom; }

    public function setInfographe(User $infographe): static
    {
        $this->infographe    = $infographe;
        $this->infographeNom = $infographe->getUserIdentifier();

        return $this;
    }

    public function getInfographieDebut(): ?\DateTimeImmutable { return $this->infographieDebut; }
    public function setInfographieDebut(?\DateTimeImmutable $debut): static { $this->infographieDebut = $debut; return $this; }
    public function getInfographieFin(): ?\DateTimeImmutable { return $this->infographieFin; }
    public function setInfographieFin(?\DateTimeImmutable $fin): static { $this->infographieFin = $fin; return $this; }
    public function getTravail(): ?string { return $this->travail; }
    public function setTravail(?string $travail): static { $this->travail = $travail; return $this; }
    public function getMotifRejet(): ?string { return $this->motifRejet; }
    public function setMotifRejet(?string $motif): static { $this->motifRejet = $motif; return $this; }
    /** @return Collection<int, BatVisuel> */
    public function getVisuels(): Collection { return $this->visuels; }
    /** @return Collection<int, SuiviBat> */
    public function getSuivis(): Collection { return $this->suivis; }
}
