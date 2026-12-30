<?php

declare(strict_types=1);

namespace App\Service\Bat;

use App\Exception\BatException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Visuels, signatures et fiches signées. Rangés hors de public/ : ils ne s'ouvrent
 * que par BatController, après contrôle des droits.
 */
class FichiersBat
{
    public const TAILLE_MAX = 20 * 1024 * 1024;

    /** Type réel du fichier (lu dans son contenu) => extension enregistrée. */
    private const TYPES = [
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
        'image/webp'      => 'webp',
        'application/pdf' => 'pdf',
    ];

    public function __construct(
        #[Autowire('%app.bat_dossier%')]
        private readonly string $dossier
    ) {
    }

    /** Aperçu du visuel : une image, pour qu'il s'affiche et s'imprime dans la fiche. */
    private const TYPES_APERCU = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
    ];

    /** @throws BatException */
    public function enregistrerApercu(mixed $fichier): string
    {
        return $this->enregistrer($fichier, self::TYPES_APERCU, 'Format refusé : l\'aperçu du visuel doit être une image JPG ou PNG. Le fichier d\'impression reste chez l\'infographe.');
    }

    /**
     * Fiche signée sur papier (photo ou PDF).
     *
     * @param array<string, string>|null $types type réel => extension
     *
     * @throws BatException
     */
    public function enregistrer(mixed $fichier, ?array $types = null, ?string $refus = null): string
    {
        if (!$fichier instanceof UploadedFile) {
            throw new BatException('Choisissez un fichier.');
        }
        if (!$fichier->isValid()) {
            throw new BatException(in_array($fichier->getError(), [\UPLOAD_ERR_INI_SIZE, \UPLOAD_ERR_FORM_SIZE], true)
                ? 'Le fichier est trop lourd (20 Mo au maximum).'
                : 'Le fichier n\'a pas été reçu en entier. Recommencez.');
        }
        if ($fichier->getSize() > self::TAILLE_MAX) {
            throw new BatException('Le fichier est trop lourd (20 Mo au maximum).');
        }
        $extension = ($types ?? self::TYPES)[(string) $fichier->getMimeType()] ?? null;
        if ($extension === null) {
            throw new BatException($refus ?? 'Format refusé : envoyez une image JPG, PNG ou WebP, ou un PDF.');
        }

        $nom = $this->nouveauNom($extension);
        $fichier->move($this->dossier, $nom);

        return $nom;
    }

    /**
     * Signature dessinée à l'écran, reçue en « data:image/png;base64,… ».
     *
     * @throws BatException
     */
    public function enregistrerSignature(string $donnees): string
    {
        $prefixe = 'data:image/png;base64,';
        $contenu = str_starts_with($donnees, $prefixe) && strlen($donnees) <= 700_000
            ? base64_decode(substr($donnees, strlen($prefixe)), true)
            : false;
        $infos = is_string($contenu) && $contenu !== '' ? @getimagesizefromstring($contenu) : false;
        if ($infos === false || $infos[2] !== \IMAGETYPE_PNG) {
            throw new BatException('La signature du client est vide ou illisible. Faites-le signer à nouveau.');
        }

        if (!is_dir($this->dossier) && !@mkdir($this->dossier, 0775, true) && !is_dir($this->dossier)) {
            throw new \RuntimeException('Dossier des BAT impossible à créer.');
        }
        $nom = $this->nouveauNom('png');
        if (file_put_contents($this->dossier . '/' . $nom, $contenu) === false) {
            throw new \RuntimeException('Signature impossible à enregistrer.');
        }

        return $nom;
    }

    public function chemin(string $nom): ?string
    {
        // Seuls les noms créés par nouveauNom() désignent un fichier de BAT.
        if (preg_match('/\A[a-f0-9]{32}\.[a-z]{3,4}\z/', $nom) !== 1) {
            return null;
        }
        $chemin = $this->dossier . '/' . $nom;

        return is_file($chemin) ? $chemin : null;
    }

    public function supprimer(string $nom): void
    {
        $chemin = $this->chemin($nom);
        if ($chemin !== null) {
            try {
                (new Filesystem())->remove($chemin);
            } catch (IOException) {
                // Un fichier resté sur le disque ne doit pas bloquer la fiche.
            }
        }
    }

    private function nouveauNom(string $extension): string
    {
        return bin2hex(random_bytes(16)) . '.' . $extension;
    }
}
