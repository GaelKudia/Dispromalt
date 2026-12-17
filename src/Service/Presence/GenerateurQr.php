<?php

declare(strict_types=1);

namespace App\Service\Presence;

use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\Writer\SvgWriter;

/**
 * Fabrique les QR codes côté serveur, en SVG (aucune extension PHP ni service externe).
 */
class GenerateurQr
{
    /** QR code en « data URI », prêt pour l'attribut src d'une balise <img>. */
    public function svgDataUri(string $contenu, int $taille = 320): string
    {
        $builder = new Builder(
            writer: new SvgWriter(),
            data: $contenu,
            errorCorrectionLevel: ErrorCorrectionLevel::Medium,
            size: $taille,
            margin: 12,
        );

        return $builder->build()->getDataUri();
    }
}
