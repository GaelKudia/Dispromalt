<?php

namespace App\Entity;

use App\Exception\BatException;
use Doctrine\ORM\Mapping as ORM;

/**
 * Un visuel d'une version de BAT (une fiche peut en porter jusqu'à BatVisuel::MAX_IMAGES),
 * avec ce que la fiche papier écrit autour : support, taille, emplacement.
 */
#[ORM\Entity]
class BatImage
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: BatVisuel::class, inversedBy: 'images')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private BatVisuel $visuel;

    #[ORM\Column]
    private int $ordre;

    /** Nom du fichier dans le dossier de stockage (jamais le nom envoyé par le navigateur). Partagé par les copies d'une version à l'autre. */
    #[ORM\Column(length: 80)]
    private string $fichier;

    /** Ex. « Vinyle », « Bâche ». */
    #[ORM\Column(length: 60, nullable: true)]
    private ?string $support = null;

    /** Ex. « Trivision 9x6m ». */
    #[ORM\Column(length: 60, nullable: true)]
    private ?string $taille = null;

    /** Ex. « Mondjiba / Ss Kintambo ». */
    #[ORM\Column(length: 180, nullable: true)]
    private ?string $emplacement = null;

    /** Vide : la quantité de la fiche s'applique. */
    #[ORM\Column(nullable: true)]
    private ?int $quantite = null;

    public function __construct(BatVisuel $visuel, int $ordre, string $fichier)
    {
        $this->visuel  = $visuel;
        $this->ordre   = $ordre;
        $this->fichier = $fichier;
    }

    /** @throws BatException */
    public function decrire(?string $support, ?string $taille, ?string $emplacement, ?string $quantite): void
    {
        $quantite = trim((string) $quantite);
        if ($quantite !== '' && (!ctype_digit($quantite) || (int) $quantite < 1 || (int) $quantite > 100000)) {
            throw new BatException('La quantité d\'un visuel doit être un nombre entier positif.');
        }

        $this->support     = self::texte($support, 60);
        $this->taille      = self::texte($taille, 60);
        $this->emplacement = self::texte($emplacement, 180);
        $this->quantite    = $quantite === '' ? null : (int) $quantite;
    }

    public function copierVers(BatVisuel $version): self
    {
        $copie = new self($version, $this->ordre, $this->fichier);
        $copie->support     = $this->support;
        $copie->taille      = $this->taille;
        $copie->emplacement = $this->emplacement;
        $copie->quantite    = $this->quantite;

        return $copie;
    }

    private static function texte(?string $valeur, int $max): ?string
    {
        $valeur = trim((string) $valeur);

        return $valeur === '' ? null : mb_substr($valeur, 0, $max);
    }

    public function getId(): ?int { return $this->id; }
    public function getVisuel(): BatVisuel { return $this->visuel; }
    public function getOrdre(): int { return $this->ordre; }
    public function setOrdre(int $ordre): void { $this->ordre = $ordre; }
    public function getFichier(): string { return $this->fichier; }
    public function getSupport(): ?string { return $this->support; }
    public function getTaille(): ?string { return $this->taille; }
    public function getEmplacement(): ?string { return $this->emplacement; }
    public function getQuantite(): ?int { return $this->quantite; }
}
