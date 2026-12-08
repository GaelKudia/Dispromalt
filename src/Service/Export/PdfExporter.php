<?php

namespace App\Service\Export;

use Dompdf\Dompdf;
use Dompdf\Options;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Twig\Environment;

/**
 * Génère des PDF « annexables » à partir d'un template Twig :
 * police avec accents (DejaVu Sans), pied de page sur chaque page
 * (référence du document + « Page X / Y »), aucune ressource distante.
 */
class PdfExporter
{
    public function __construct(private Environment $twig) {}

    /**
     * @param string $orientation 'portrait' | 'landscape'
     * @param bool   $telecharger true = pièce jointe, false = aperçu dans le navigateur
     */
    public function reponse(
        string $template,
        array $vars,
        string $nomFichier,
        string $piedDePage,
        string $orientation = 'landscape',
        bool $telecharger = true
    ): Response {
        $html = $this->twig->render($template, $vars);

        $options = new Options();
        $options->setDefaultFont('DejaVu Sans');
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', $orientation);
        $dompdf->render();

        $canvas = $dompdf->getCanvas();
        $police = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
        $largeur = $canvas->get_width();
        $hauteur = $canvas->get_height();
        $gris = [0.45, 0.45, 0.45];
        $canvas->page_text(28, $hauteur - 22, $piedDePage, $police, 7, $gris);
        $canvas->page_text($largeur - 85, $hauteur - 22, 'Page {PAGE_NUM} / {PAGE_COUNT}', $police, 7, $gris);

        $response = new Response($dompdf->output());
        $response->headers->set('Content-Type', 'application/pdf');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(
            $telecharger ? ResponseHeaderBag::DISPOSITION_ATTACHMENT : ResponseHeaderBag::DISPOSITION_INLINE,
            $nomFichier,
            $this->ascii($nomFichier)
        ));
        return $response;
    }

    private function ascii(string $nom): string
    {
        $t = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $nom);
        return preg_replace('/[^A-Za-z0-9._-]/', '_', $t !== false ? $t : 'document.pdf');
    }
}
