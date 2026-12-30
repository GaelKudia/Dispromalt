<?php

namespace App\Entity;

use App\Exception\BatException;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Une version du BAT : ses visuels (BatImage) et ses couleurs dominantes (BatCouleur),
 * préparés par l'infographie. Tant qu'elle n'est pas envoyée, c'est un brouillon que
 * seule l'infographie voit et modifie ; une fois envoyée, elle ne change plus.
 * L'accord du client est porté par la version : une nouvelle version repart donc toujours sans accord.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_bat_visuel_version', columns: ['bat_id', 'version'])]
class BatVisuel
{
    public const ACCORD_SIGNATURE = 'SIGNATURE';
    public const ACCORD_PAPIER    = 'PAPIER';
    /** Signé par le client lui-même, depuis le lien envoyé par le commercial. */
    public const ACCORD_LIEN      = 'LIEN';

    /** Durée de validité du lien envoyé au client. */
    public const DUREE_LIEN = '+7 days';

    public const MAX_IMAGES   = 6;
    public const MAX_COULEURS = 8;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Bat::class, inversedBy: 'visuels')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Bat $bat;

    #[ORM\Column]
    private int $version;

    /** @var Collection<int, BatImage> */
    #[ORM\OneToMany(targetEntity: BatImage::class, mappedBy: 'visuel', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['ordre' => 'ASC'])]
    private Collection $images;

    /** @var Collection<int, BatCouleur> */
    #[ORM\OneToMany(targetEntity: BatCouleur::class, mappedBy: 'visuel', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['ordre' => 'ASC'])]
    private Collection $couleurs;

    /** Vides tant que la version est un brouillon de l'infographie. */
    #[ORM\Column(length: 180, nullable: true)]
    private ?string $deposePar = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $deposeLe = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $accordMode = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $accordNom = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $accordLe = null;

    /** Signature au doigt (PNG) ou photo de la fiche signée. */
    #[ORM\Column(length: 80, nullable: true)]
    private ?string $accordFichier = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $accordRecueilliPar = null;

    /** Jeton du lien de validation envoyé au client (256 bits, base64url) ; effacé dès qu'il a servi. */
    #[ORM\Column(length: 43, unique: true, nullable: true)]
    private ?string $lienJeton = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lienExpire = null;

    /** Brouillon, vide ou repris de la version précédente pour n'y changer que ce qu'il faut. */
    public function __construct(Bat $bat, int $version, ?self $precedente = null)
    {
        $this->bat      = $bat;
        $this->version  = $version;
        $this->images   = new ArrayCollection();
        $this->couleurs = new ArrayCollection();
        foreach ($precedente?->images ?? [] as $image) {
            $this->images->add($image->copierVers($this));
        }
        foreach ($precedente?->couleurs ?? [] as $couleur) {
            $this->couleurs->add($couleur->copierVers($this));
        }
    }

    /** @throws BatException */
    public function ajouterImage(string $fichier): BatImage
    {
        $this->exigerBrouillon();
        if ($this->images->count() >= self::MAX_IMAGES) {
            throw new BatException(sprintf('%d visuels au maximum par fiche.', self::MAX_IMAGES));
        }
        $image = new BatImage($this, $this->dernierOrdre($this->images) + 1, $fichier);
        $this->images->add($image);

        return $image;
    }

    /** @throws BatException */
    public function retirerImage(BatImage $image): void
    {
        $this->exigerBrouillon();
        $this->images->removeElement($image);
    }

    /** Échange le visuel avec celui qui le précède. */
    public function monterImage(BatImage $image): void
    {
        $this->exigerBrouillon();
        $precedente = null;
        foreach ($this->getImages() as $i) {
            if ($i === $image) {
                break;
            }
            $precedente = $i;
        }
        if ($precedente !== null) {
            $ordre = $precedente->getOrdre();
            $precedente->setOrdre($image->getOrdre());
            $image->setOrdre($ordre);
        }
    }

    /**
     * @param array{0: ?string, 1: ?string, 2: ?string, 3: ?string} $cmjn
     *
     * @throws BatException
     */
    public function ajouterCouleur(string $hex, ?string $pantone, array $cmjn): void
    {
        $this->exigerBrouillon();
        if ($this->couleurs->count() >= self::MAX_COULEURS) {
            throw new BatException(sprintf('%d couleurs au maximum par fiche.', self::MAX_COULEURS));
        }
        $this->couleurs->add(new BatCouleur($this, $this->dernierOrdre($this->couleurs) + 1, $hex, $pantone, $cmjn));
    }

    /** @throws BatException */
    public function retirerCouleur(BatCouleur $couleur): void
    {
        $this->exigerBrouillon();
        $this->couleurs->removeElement($couleur);
    }

    /** @throws BatException */
    public function envoyer(User $par): void
    {
        $this->exigerBrouillon();
        if ($this->images->isEmpty()) {
            throw new BatException('Ajoutez au moins un visuel avant d\'envoyer.');
        }
        $this->deposePar = $par->getUserIdentifier();
        $this->deposeLe  = new \DateTimeImmutable();
    }

    /** @param User|string $recueilliPar le commercial, ou un libellé quand le client a signé lui-même */
    public function accorder(string $mode, string $nom, string $fichier, User|string $recueilliPar): void
    {
        $this->accordMode         = $mode;
        $this->accordNom          = $nom;
        $this->accordFichier      = $fichier;
        $this->accordLe           = new \DateTimeImmutable();
        $this->accordRecueilliPar = $recueilliPar instanceof User ? $recueilliPar->getUserIdentifier() : $recueilliPar;
        $this->fermerLien();
    }

    /** Nouveau lien pour le client ; l'ancien cesse aussitôt de fonctionner. */
    public function creerLien(): void
    {
        if ($this->isAccorde() || !$this->isEnvoye()) {
            throw new BatException('Cette version ne peut pas être envoyée au client.');
        }
        $this->lienJeton  = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->lienExpire = new \DateTimeImmutable(self::DUREE_LIEN);
    }

    public function fermerLien(): void
    {
        $this->lienJeton  = null;
        $this->lienExpire = null;
    }

    /** Le lien existe et n'a pas expiré (l'étape de la fiche est contrôlée par Bat::lienClientOuvert). */
    public function isLienActif(): bool
    {
        return $this->lienJeton !== null && $this->lienExpire > new \DateTimeImmutable() && !$this->isAccorde();
    }

    private function exigerBrouillon(): void
    {
        if ($this->isEnvoye()) {
            throw new BatException('Cette version est déjà envoyée : elle ne change plus.');
        }
    }

    /** @param Collection<int, BatImage|BatCouleur> $elements */
    private function dernierOrdre(Collection $elements): int
    {
        return array_reduce($elements->toArray(), static fn (int $max, $e) => max($max, $e->getOrdre()), 0);
    }

    /** @return list<BatImage> dans l'ordre d'affichage */
    public function getImages(): array
    {
        $images = $this->images->toArray();
        usort($images, static fn (BatImage $a, BatImage $b) => $a->getOrdre() <=> $b->getOrdre());

        return $images;
    }

    /** @return list<BatCouleur> */
    public function getCouleurs(): array
    {
        $couleurs = $this->couleurs->toArray();
        usort($couleurs, static fn (BatCouleur $a, BatCouleur $b) => $a->getOrdre() <=> $b->getOrdre());

        return $couleurs;
    }

    public function getImage(int $id): ?BatImage
    {
        return $this->images->findFirst(static fn ($k, BatImage $i) => $i->getId() === $id);
    }

    public function getCouleur(int $id): ?BatCouleur
    {
        return $this->couleurs->findFirst(static fn ($k, BatCouleur $c) => $c->getId() === $id);
    }

    public function isEnvoye(): bool { return $this->deposeLe !== null; }
    public function isAccordPdf(): bool { return str_ends_with((string) $this->accordFichier, '.pdf'); }
    public function isAccorde(): bool { return $this->accordLe !== null; }
    public function getId(): ?int { return $this->id; }
    public function getBat(): Bat { return $this->bat; }
    public function getVersion(): int { return $this->version; }
    public function getDeposePar(): ?string { return $this->deposePar; }
    public function getDeposeLe(): ?\DateTimeImmutable { return $this->deposeLe; }
    public function getAccordMode(): ?string { return $this->accordMode; }
    public function getAccordNom(): ?string { return $this->accordNom; }
    public function getAccordLe(): ?\DateTimeImmutable { return $this->accordLe; }
    public function getAccordFichier(): ?string { return $this->accordFichier; }
    public function getAccordRecueilliPar(): ?string { return $this->accordRecueilliPar; }
    public function getLienJeton(): ?string { return $this->lienJeton; }
    public function getLienExpire(): ?\DateTimeImmutable { return $this->lienExpire; }
}
