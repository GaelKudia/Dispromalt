<?php

namespace App\Controller;

use App\Exception\PresenceException;
use App\Service\Presence\ActivationTelephone;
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
        $reponse->headers->setCookie(Cookie::create(ActivationTelephone::COOKIE)
            ->withValue($resultat['jeton'])
            ->withExpires(new \DateTimeImmutable(sprintf('+%d days', ActivationTelephone::DUREE_COOKIE_JOURS)))
            ->withPath(ActivationTelephone::CHEMIN_COOKIE)
            ->withSecure($request->isSecure())
            ->withHttpOnly(true)
            ->withSameSite(Cookie::SAMESITE_LAX));

        return $reponse;
    }

    /** Permet à l'agent (ou à l'admin) de vérifier à qui ce téléphone est lié. */
    #[Route('/mon-telephone', name: 'app_pointage_mon_telephone', methods: ['GET'])]
    public function monTelephone(Request $request, ActivationTelephone $activation): Response
    {
        $appareil = $activation->appareilPourJeton($request->cookies->get(ActivationTelephone::COOKIE));

        return $this->render('presence/telephone/mon_telephone.html.twig', ['appareil' => $appareil]);
    }
}
