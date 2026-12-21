<?php

namespace App\Controller;

use App\Entity\Agent;
use App\Entity\Pointage;
use App\Entity\User;
use App\Exception\PresenceException;
use App\Repository\AgentRepository;
use App\Repository\PointageRepository;
use App\Service\Presence\EnregistrementPointage;
use App\Service\Presence\HorairePointage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Pointage des agents sans smartphone par la guérite : une liste, un bouton « Arrivé ».
 * L'heure et le statut (P / R) sont fixés par le serveur, jamais saisis.
 */
#[Route('/guerite/pointage')]
#[IsGranted('ROLE_GUERITE')]
class GueritePointageController extends AbstractController
{
    #[Route('', name: 'app_guerite_pointage', methods: ['GET'])]
    public function liste(AgentRepository $agents, PointageRepository $pointages, HorairePointage $horaire, EnregistrementPointage $enregistrement): Response
    {
        $maintenant = $horaire->maintenant();

        return $this->render('presence/guerite.html.twig', [
            'agents'     => $agents->actifs(Agent::MODE_GUERITE),
            'pointages'  => $pointages->pourJourParAgent($maintenant),
            'message'    => $enregistrement->messageFenetre(),
            'maintenant' => $maintenant,
        ]);
    }

    #[Route('/{id}/arrivee', name: 'app_guerite_pointage_arrivee', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function arrivee(Agent $agent, Request $request, EnregistrementPointage $enregistrement): Response
    {
        if (!$this->isCsrfTokenValid('guerite_arrivee_' . $agent->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Jeton de sécurité invalide, recommencez.');
        } elseif ($agent->getModePointage() !== Agent::MODE_GUERITE) {
            $this->addFlash('danger', sprintf('%s ne se pointe pas à la guérite.', $agent->getNom()));
        } else {
            try {
                $utilisateur = $this->getUser();
                $resultat = $enregistrement->arrivee($agent, Pointage::SOURCE_GUERITE, $utilisateur instanceof User ? $utilisateur : null);
                $p = $resultat['pointage'];
                $this->addFlash($resultat['nouveau'] ? ($p->getStatut() === Pointage::RETARD ? 'warning' : 'success') : 'info', $resultat['nouveau']
                    ? sprintf('%s : arrivée à %s — %s.', $agent->getNom(), $p->getHeureArrivee()?->format('H:i'), $p->getLibelleStatut())
                    : sprintf('%s avait déjà pointé.', $agent->getNom()));
            } catch (PresenceException $e) {
                $this->addFlash('danger', $e->getMessage());
            }
        }

        return $this->redirectToRoute('app_guerite_pointage');
    }

    #[Route('/annuler/{id}', name: 'app_guerite_pointage_annuler', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function annuler(Pointage $pointage, Request $request, EnregistrementPointage $enregistrement): Response
    {
        $utilisateur = $this->getUser();

        if (!$this->isCsrfTokenValid('guerite_annuler_' . $pointage->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Jeton de sécurité invalide, recommencez.');
        } elseif (!$utilisateur instanceof User) {
            throw $this->createAccessDeniedException();
        } else {
            $nom = $pointage->getAgent()->getNom();
            try {
                $enregistrement->annulerSaisieGuerite($pointage, $utilisateur);
                $this->addFlash('info', sprintf('Arrivée de %s annulée.', $nom));
            } catch (PresenceException $e) {
                $this->addFlash('danger', $e->getMessage());
            }
        }

        return $this->redirectToRoute('app_guerite_pointage');
    }
}
