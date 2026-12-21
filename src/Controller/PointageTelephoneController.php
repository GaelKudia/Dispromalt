<?php

namespace App\Controller;

use App\Entity\Agent;
use App\Entity\Pointage;
use App\Exception\PresenceException;
use App\Service\Presence\ActivationTelephone;
use App\Service\Presence\EnregistrementPointage;
use App\Service\Presence\JetonQrPointage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Pages publiques ouvertes depuis le téléphone de l'agent (pas de compte, pas de mot de passe).
 * L'agent est reconnu par le jeton du cookie posé à l'activation.
 */
#[Route('/pointage')]
class PointageTelephoneController extends AbstractController
{
    /**
     * Le GET n'active rien : les aperçus de liens (WhatsApp, appareil photo…) ouvrent l'URL
     * sans l'agent ; seule la confirmation (POST) consomme le code.
     */
    #[Route('/activer/{code}', name: 'app_pointage_activer', methods: ['GET'], requirements: ['code' => '[A-Za-z0-9_-]{20,100}'])]
    public function confirmer(string $code, Request $request, ActivationTelephone $activation): Response
    {
        $codeActivation = $activation->codeUtilisable($code);
        $dejaLie = $activation->appareilPourJeton($request->cookies->get(ActivationTelephone::COOKIE));

        return $this->render('presence/telephone/activer.html.twig', [
            'code'    => $code,
            'agent'   => $codeActivation?->getAgent(),
            'dejaLie' => $dejaLie,
            'erreur'  => $codeActivation === null ? 'Ce code d\'activation a expiré ou a déjà servi. Demandez-en un nouveau à l\'administrateur.' : null,
        ], new Response(status: $codeActivation === null ? 410 : 200));
    }

    #[Route('/activer/{code}', name: 'app_pointage_activer_confirmer', methods: ['POST'], requirements: ['code' => '[A-Za-z0-9_-]{20,100}'])]
    public function activer(string $code, Request $request, ActivationTelephone $activation): Response
    {
        try {
            $resultat = $activation->activer(
                $code,
                $request->cookies->get(ActivationTelephone::COOKIE),
                $request->headers->get('User-Agent')
            );
        } catch (PresenceException $e) {
            return $this->render('presence/telephone/activer.html.twig', [
                'code' => $code, 'agent' => null, 'dejaLie' => null, 'erreur' => $e->getMessage(),
            ], new Response(status: 409));
        }

        $reponse = $this->render('presence/telephone/active.html.twig', ['agent' => $resultat['agent']]);
        $reponse->headers->setCookie(self::cookie($resultat['jeton'], $request));

        return $reponse;
    }

    /**
     * Scan du QR de la borne : le lien ouvert par l'appareil photo enregistre l'arrivée.
     * Un GET suffit ici : sans le cookie du téléphone activé, rien n'est enregistré
     * (un aperçu de lien ou un autre téléphone ne peut donc pas pointer).
     */
    #[Route('/scan', name: 'app_pointage_scan', methods: ['GET'])]
    public function scan(
        Request $request,
        ActivationTelephone $activation,
        JetonQrPointage $jetons,
        EnregistrementPointage $enregistrement,
        EntityManagerInterface $em,
        ClockInterface $horloge,
    ): Response {
        $jetonCookie = $request->cookies->get(ActivationTelephone::COOKIE);
        $appareil = $activation->appareilPourJeton($jetonCookie);

        if ($appareil === null) {
            return $this->resultat('Ce téléphone n\'est pas activé pour le pointage. Demandez l\'activation à l\'administrateur.', 403);
        }

        $agent = $appareil->getAgent();
        if ($agent->getModePointage() !== Agent::MODE_SMARTPHONE || !$agent->isActif()) {
            return $this->resultat('Vous ne pointez plus par téléphone. Adressez-vous au comptable.', 403, $agent);
        }

        if ($jetons->verifier((string) $request->query->get('t', '')) !== JetonQrPointage::TYPE_ARRIVEE) {
            return $this->resultat('QR code expiré ou invalide. Scannez de nouveau le QR affiché à l\'écran de la guérite.', 400, $agent);
        }

        try {
            $resultat = $enregistrement->arrivee($agent, Pointage::SOURCE_QR);
        } catch (PresenceException $e) {
            return $this->resultat($e->getMessage(), 409, $agent);
        }

        $appareil->marquerUtilise($horloge->now()->setTimezone(new \DateTimeZone(date_default_timezone_get())));
        $em->flush();

        $reponse = $this->render('presence/telephone/scan.html.twig', [
            'agent'    => $agent,
            'pointage' => $resultat['pointage'],
            'nouveau'  => $resultat['nouveau'],
            'erreur'   => null,
        ]);
        // Chaque pointage prolonge la durée de vie du cookie : un agent assidu ne perd jamais son activation.
        $reponse->headers->setCookie(self::cookie((string) $jetonCookie, $request));

        return $reponse;
    }

    private function resultat(string $erreur, int $statut, ?Agent $agent = null): Response
    {
        return $this->render('presence/telephone/scan.html.twig', [
            'agent' => $agent, 'pointage' => null, 'nouveau' => false, 'erreur' => $erreur,
        ], new Response(status: $statut));
    }

    private static function cookie(string $jeton, Request $request): Cookie
    {
        return Cookie::create(ActivationTelephone::COOKIE)
            ->withValue($jeton)
            ->withExpires(new \DateTimeImmutable(sprintf('+%d days', ActivationTelephone::DUREE_COOKIE_JOURS)))
            ->withPath(ActivationTelephone::CHEMIN_COOKIE)
            ->withSecure($request->isSecure())
            ->withHttpOnly(true)
            ->withSameSite(Cookie::SAMESITE_LAX);
    }

    /** Permet à l'agent (ou à l'admin) de vérifier à qui ce téléphone est lié. */
    #[Route('/mon-telephone', name: 'app_pointage_mon_telephone', methods: ['GET'])]
    public function monTelephone(Request $request, ActivationTelephone $activation): Response
    {
        $appareil = $activation->appareilPourJeton($request->cookies->get(ActivationTelephone::COOKIE));

        return $this->render('presence/telephone/mon_telephone.html.twig', ['appareil' => $appareil]);
    }
}
