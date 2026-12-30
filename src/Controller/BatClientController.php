<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\BatImage;
use App\Entity\BatVisuel;
use App\Exception\BatException;
use App\Service\Bat\CircuitBat;
use App\Service\Bat\FichiersBat;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Page du client, sans compte : il ouvre le lien reçu par WhatsApp ou e-mail, regarde le BAT,
 * puis le signe ou demande une modification. Le jeton (256 bits) est la seule clé : la page ne
 * montre que le BAT lui-même, jamais la facture, le suivi interne ni les autres fiches.
 */
#[Route('/bat/client/{jeton}', requirements: ['jeton' => '[A-Za-z0-9_-]{43}'])]
class BatClientController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CircuitBat $circuit,
    ) {
    }

    #[Route('', name: 'app_bat_client', methods: ['GET'])]
    public function page(string $jeton, Request $request): Response
    {
        $visuel = $this->visuel($jeton);
        if ($visuel === null || !$visuel->getBat()->lienClientOuvert($visuel)) {
            // Après sa réponse, le client voit le message de confirmation ; sinon, lien inconnu ou fermé.
            $session = $request->hasPreviousSession() ? $request->getSession() : null;
            $merci   = $session?->getFlashBag()->get('bat_client_merci') ?? [];

            return $this->securiser($this->render('bat/client/ferme.html.twig', ['merci' => $merci[0] ?? null]), $merci === [] ? 404 : 200);
        }

        return $this->securiser($this->render('bat/client/page.html.twig', [
            'bat'    => $visuel->getBat(),
            'visuel' => $visuel,
            'jeton'  => $jeton,
        ]));
    }

    #[Route('/valider', name: 'app_bat_client_valider', methods: ['POST'])]
    public function valider(string $jeton, Request $request): Response
    {
        return $this->repondre($jeton, $request, 'Merci, votre accord est enregistré. Dispromalt lance la suite de votre commande.',
            fn (BatVisuel $v) => $this->circuit->accorderEnLigne($v, (string) $request->request->get('nom_client'), (string) $request->request->get('signature')));
    }

    #[Route('/modifier', name: 'app_bat_client_modifier', methods: ['POST'])]
    public function modifier(string $jeton, Request $request): Response
    {
        return $this->repondre($jeton, $request, 'Merci, votre demande est transmise. Vous recevrez un nouveau BAT à valider.',
            fn (BatVisuel $v) => $this->circuit->refuserEnLigne($v, (string) $request->request->get('nom_client'), (string) $request->request->get('motif')));
    }

    #[Route('/image/{image}', name: 'app_bat_client_image', methods: ['GET'], requirements: ['image' => '\d+'])]
    public function image(string $jeton, int $image, FichiersBat $fichiers): Response
    {
        $visuel = $this->visuel($jeton);
        $fichier = $visuel !== null && $visuel->getBat()->lienClientOuvert($visuel) ? $visuel->getImage($image) : null;
        $chemin = $fichier instanceof BatImage ? $fichiers->chemin($fichier->getFichier()) : null;
        if ($chemin === null) {
            throw $this->createNotFoundException();
        }

        $reponse = new BinaryFileResponse($chemin);
        $reponse->headers->set('X-Content-Type-Options', 'nosniff');

        return $this->securiser($reponse);
    }

    private function repondre(string $jeton, Request $request, string $merci, callable $action): Response
    {
        $visuel = $this->visuel($jeton);
        if ($visuel === null) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('bat_client_' . $jeton, (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'La page a expiré. Recommencez.');
        } else {
            try {
                $action($visuel);
                $this->addFlash('bat_client_merci', $merci);
            } catch (BatException $e) {
                $this->addFlash('danger', $e->getMessage());
            }
        }

        return $this->redirectToRoute('app_bat_client', ['jeton' => $jeton]);
    }

    private function visuel(string $jeton): ?BatVisuel
    {
        return $this->em->getRepository(BatVisuel::class)->findOneBy(['lienJeton' => $jeton]);
    }

    /** Lien secret dans l'adresse : ni moteur de recherche, ni cache partagé, ni référent transmis. */
    private function securiser(Response $reponse, int $code = 200): Response
    {
        $reponse->setStatusCode($code);
        $reponse->setPrivate();
        $reponse->headers->addCacheControlDirective('no-store');
        $reponse->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $reponse->headers->set('Referrer-Policy', 'no-referrer');
        $reponse->headers->set('X-Frame-Options', 'DENY');

        return $reponse;
    }
}
