<?php

namespace App\Entity;

use App\Exception\BatException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Couleur dominante imposée par l'infographie pour une version de BAT :
 * teinte, référence Pantone et valeurs CMJN à respecter à l'impression.
 */
#[ORM\Entity]
class BatCouleur
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: BatVisuel::class, inversedBy: 'couleurs')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private BatVisuel $visuel;

    #[ORM\Column]
    private int $ordre;

    /** « #RRGGBB », pour le carré de couleur. */
    #[ORM\Column(length: 7)]
    private string $hex;

    #[ORM\Column(length: 60, nullable: true)]
    private ?string $pantone;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $cyan;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $magenta;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $jaune;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $noir;

    /**
     * @param array{0: ?string, 1: ?string, 2: ?string, 3: ?string} $cmjn en %, vides = calculés depuis la teinte
     *
     * @throws BatException
     */
    public function __construct(BatVisuel $visuel, int $ordre, string $hex, ?string $pantone, array $cmjn)
    {
        $hex = strtoupper(trim($hex));
        if (preg_match('/^#[0-9A-F]{6}$/', $hex) !== 1) {
            throw new BatException('Choisissez la couleur.');
        }

        $valeurs = array_map(static fn ($v) => trim((string) $v), array_values($cmjn) + ['', '', '', '']);
        $valeurs = array_slice($valeurs, 0, 4);
        if (implode('', $valeurs) === '') {
            $valeurs = self::cmjnDepuis($hex);
        }
        foreach ($valeurs as $v) {
            if (!is_int($v) && (!ctype_digit($v) || (int) $v > 100)) {
                throw new BatException('Les valeurs CMJN vont de 0 à 100 %.');
            }
        }

        $this->visuel  = $visuel;
        $this->ordre   = $ordre;
        $this->hex     = $hex;
        $pantone       = trim((string) $pantone);
        $this->pantone = $pantone === '' ? null : mb_substr($pantone, 0, 60);
        [$this->cyan, $this->magenta, $this->jaune, $this->noir] = array_map('intval', $valeurs);
    }

    /**
     * Conversion simple RVB → CMJN, en %. Point de départ que l'infographe corrige d'après son profil.
     *
     * @return array{int, int, int, int}
     */
    public static function cmjnDepuis(string $hex): array
    {
        [$r, $v, $b] = array_map(static fn (string $p) => hexdec($p) / 255, str_split(substr($hex, 1), 2));
        $noir = 1 - max($r, $v, $b);
        if ($noir >= 1) {
            return [0, 0, 0, 100];
        }

        return [
            (int) round((1 - $r - $noir) / (1 - $noir) * 100),
            (int) round((1 - $v - $noir) / (1 - $noir) * 100),
            (int) round((1 - $b - $noir) / (1 - $noir) * 100),
            (int) round($noir * 100),
        ];
    }

    public function copierVers(BatVisuel $version): self
    {
        return new self($version, $this->ordre, $this->hex, $this->pantone, [(string) $this->cyan, (string) $this->magenta, (string) $this->jaune, (string) $this->noir]);
    }

    /** « C 0 % M 36 % J 54 % N 31 % » */
    public function getCmjn(): string
    {
        return sprintf('C %d %% · M %d %% · J %d %% · N %d %%', $this->cyan, $this->magenta, $this->jaune, $this->noir);
    }

    public function getId(): ?int { return $this->id; }
    public function getVisuel(): BatVisuel { return $this->visuel; }
    public function getOrdre(): int { return $this->ordre; }
    public function getHex(): string { return $this->hex; }
    public function getPantone(): ?string { return $this->pantone; }
    public function getCyan(): int { return $this->cyan; }
    public function getMagenta(): int { return $this->magenta; }
    public function getJaune(): int { return $this->jaune; }
    public function getNoir(): int { return $this->noir; }
}
