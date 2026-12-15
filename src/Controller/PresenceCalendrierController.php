<?php

namespace App\Controller;

use App\Entity\JourCalendrier;
use App\Entity\User;
use App\Repository\JourCalendrierRepository;
use App\Service\Presence\CalendrierPresence;
use App\Service\Presence\HorairePointage;
use App\Service\Presence\ValidationPresence;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Calendrier de travail fixé par le comptable désigné : jours chômés et jours travaillés exceptionnels.
 * La borne n'affiche le QR que les jours ouvrables de ce calendrier.
 */
#[Route('/presences/calendrier')]
#[IsGranted('ROLE_GESTION_PRESENCE')]
class PresenceCalendrierController extends AbstractController
{
    #[Route('', name: 'app_presence_calendrier', methods: ['GET'])]
    public function index(Request $request, JourCalendrierRepository $jours, HorairePointage $horaire): Response
    {
        $anneeCourante = (int) $horaire->aujourdhui()->format('Y');
        $annee = $request->query->getInt('annee', $anneeCourante);
        if ($annee < 2020 || $annee > 2100) {
            $annee = $anneeCourante;
        }

        $exceptions = $jours->entre(new \DateTimeImmutable("$annee-01-01"), new \DateTimeImmutable("$annee-12-31"));

        $feries = [];
        foreach (CalendrierPresence::FERIES_LEGAUX as $mmjj => $libelle) {
            $date = new \DateTimeImmutable("$annee-$mmjj");
            $feries[] = ['date' => $date, 'libelle' => $libelle, 'exception' => $exceptions[$date->format('Y-m-d')] ?? null];
        }

        return $this->render('presence/calendrier.html.twig', [
            'annee'      => $annee,
            'feries'     => $feries,
            'exceptions' => $exceptions,
            'horaire'    => $horaire,
        ]);
    }

    #[Route('/enregistrer', name: 'app_presence_calendrier_enregistrer', methods: ['POST'])]
    public function enregistrer(Request $request, JourCalendrierRepository $jours, EntityManagerInterface $em, ValidationPresence $validation): Response
    {
        $dateBrute = (string) $request->request->get('date', '');
        $date      = \DateTimeImmutable::createFromFormat('!Y-m-d', $dateBrute);
        $ouvrable  = $request->request->get('type') === 'ouvrable';
        $libelle   = mb_substr(trim((string) $request->request->get('libelle', '')), 0, 150);

        if (!$this->isCsrfTokenValid('calendrier_presence', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Jeton de sécurité invalide, recommencez.');
        } elseif ($date === false || $date->format('Y-m-d') !== $dateBrute) {
            $this->addFlash('danger', 'Date invalide.');
        } elseif ($validation->estVerrouille($date)) {
            $this->addFlash('danger', 'Ce jour appartient à une période soumise ou validée par le coordonnateur : le calendrier ne peut plus changer.');
        } else {
            $existant = $jours->entre($date, $date)[$date->format('Y-m-d')] ?? null;
            if ($existant !== null) {
                $existant->setOuvrable($ouvrable)->setLibelle($libelle !== '' ? $libelle : $existant->getLibelle());
            } else {
                $jour = new JourCalendrier($date, $ouvrable, $libelle);
                $utilisateur = $this->getUser();
                $jour->setCreePar($utilisateur instanceof User ? $utilisateur : null);
                $em->persist($jour);
            }
            $em->flush();
            $this->addFlash('success', sprintf('%s : %s.', $date->format('d/m/Y'), $ouvrable ? 'jour travaillé' : 'jour chômé'));

            return $this->redirectToRoute('app_presence_calendrier', ['annee' => $date->format('Y')]);
        }

        return $this->redirectToRoute('app_presence_calendrier');
    }

    #[Route('/{id}/supprimer', name: 'app_presence_calendrier_supprimer', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function supprimer(JourCalendrier $jour, Request $request, EntityManagerInterface $em, ValidationPresence $validation): Response
    {
        $annee = $jour->getJour()->format('Y');

        if (!$this->isCsrfTokenValid('supprimer_jour_' . $jour->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Jeton de sécurité invalide, recommencez.');
        } elseif ($validation->estVerrouille($jour->getJour())) {
            $this->addFlash('danger', 'Ce jour appartient à une période soumise ou validée par le coordonnateur : le calendrier ne peut plus changer.');
        } else {
            $em->remove($jour);
            $em->flush();
            $this->addFlash('success', sprintf('Exception du %s retirée : la règle normale s\'applique de nouveau.', $jour->getJour()->format('d/m/Y')));
        }

        return $this->redirectToRoute('app_presence_calendrier', ['annee' => $annee]);
    }
}
