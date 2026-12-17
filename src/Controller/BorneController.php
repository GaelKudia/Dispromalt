<?php

namespace App\Controller;

use App\Entity\Agent;
use App\Repository\AgentRepository;
use App\Repository\PointageRepository;
use App\Service\Presence\EnregistrementPointage;
use App\Service\Presence\GenerateurQr;
use App\Service\Presence\HorairePointage;
use App\Service\Presence\JetonQrPointage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Écran de la borne de pointage, posé à la guérite (tablette ou PC).
 * Affiche le QR qui change toutes les 30 secondes, de l'ouverture à la fermeture,
 * les jours ouvrables seulement. Personne n'a rien à saisir.
 */
#[Route('/borne')]
#[IsGranted(new Expression("is_granted('ROLE_BORNE') or is_granted('ROLE_GUERITE')"))]
class BorneController extends AbstractController
{
    public function __construct(
        private readonly HorairePointage $horaire,
        private readonly EnregistrementPointage $enregistrement,
        private readonly JetonQrPointage $jetons,
        private readonly GenerateurQr $qr,
        private readonly PointageRepository $pointages,
        private readonly AgentRepository $agents,
    ) {
    }

    #[Route('', name: 'app_borne', methods: ['GET'])]
    public function ecran(): Response
    {
        return $this->render('presence/borne.html.twig', [
            'etat'                 => $this->etat(),
            'horaire_debut_retard' => $this->horaire->getHeureDebutRetard(),
        ]);
    }

    #[Route('/etat', name: 'app_borne_etat', methods: ['GET'])]
    public function etatJson(): JsonResponse
    {
        return $this->json($this->etat());
    }

    /**
     * @return array{etat: string, message: ?string, heure: string, date: string, qr: ?string, expireDans: int, arrivees: int, attendus: int}
     */
    private function etat(): array
    {
        $maintenant = $this->horaire->maintenant();
        $etat = $this->horaire->etatFenetre($maintenant);

        $qr = null;
        $expireDans = 0;
        if ($etat === HorairePointage::FENETRE_OUVERTE) {
            $jeton = $this->jetons->generer();
            $lien = $this->generateUrl('app_pointage_scan', ['t' => $jeton['jeton']], UrlGeneratorInterface::ABSOLUTE_URL);
            $qr = $this->qr->svgDataUri($lien, 420);
            $expireDans = $jeton['expireDans'];
        }

        return [
            'etat'       => $etat,
            'message'    => $this->enregistrement->messageFenetre($etat),
            'heure'      => $maintenant->format('H:i:s'),
            'date'       => $maintenant->format('d/m/Y'),
            'qr'         => $qr,
            'expireDans' => $expireDans,
            'arrivees'   => $this->pointages->compterArrivees($maintenant),
            'attendus'   => count($this->agents->actifs(Agent::MODE_SMARTPHONE)) + count($this->agents->actifs(Agent::MODE_GUERITE)),
        ];
    }
}
