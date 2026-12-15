<?php

namespace App\Controller;

use App\Entity\Agent;
use App\Entity\User;
use App\Form\AgentType;
use App\Repository\AgentRepository;
use App\Repository\AppareilPointageRepository;
use App\Service\Presence\ActivationTelephone;
use App\Service\Presence\ImportAgents;
use Doctrine\ORM\EntityManagerInterface;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Fiches des agents : gérées par le comptable désigné (ROLE_GESTION_PRESENCE).
 * L'activation des téléphones reste réservée aux administrateurs (AdminPresenceController).
 */
#[Route('/presences/agents')]
#[IsGranted('ROLE_GESTION_PRESENCE')]
class PresenceAgentController extends AbstractController
{
    #[Route('', name: 'app_presence_agents', methods: ['GET'])]
    public function liste(Request $request, AgentRepository $agents, AppareilPointageRepository $appareils): Response
    {
        $recherche = trim((string) $request->query->get('q', ''));
        $mode      = (string) $request->query->get('mode', '');
        $statut    = (string) $request->query->get('statut', 'actifs');

        $qb = $agents->createQueryBuilder('a')->leftJoin('a.service', 's')->addSelect('s')->orderBy('a.nom', 'ASC');
        if ($recherche !== '') {
            $qb->andWhere('a.nom LIKE :q OR a.matricule LIKE :q OR a.fonction LIKE :q')
               ->setParameter('q', '%' . addcslashes($recherche, '%_') . '%');
        }
        if (in_array($mode, Agent::MODES, true)) {
            $qb->andWhere('a.modePointage = :mode')->setParameter('mode', $mode);
        }
        if ($statut === 'actifs') {
            $qb->andWhere('a.actif = true');
        } elseif ($statut === 'inactifs') {
            $qb->andWhere('a.actif = false');
        }

        return $this->render('presence/agents/liste.html.twig', [
            'agents'     => $qb->getQuery()->getResult(),
            'telephones' => $appareils->actifsParAgent(),
            'recherche'  => $recherche,
            'mode'       => $mode,
            'statut'     => $statut,
        ]);
    }

    #[Route('/nouveau', name: 'app_presence_agent_nouveau', methods: ['GET', 'POST'])]
    public function nouveau(Request $request, EntityManagerInterface $em, AgentRepository $agents): Response
    {
        $form = $this->createForm(AgentType::class, ['actif' => true, 'modePointage' => Agent::MODE_SMARTPHONE]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $donnees = $form->getData();
            if ($agents->findOneBy(['matricule' => trim($donnees['matricule'])]) !== null) {
                $this->addFlash('danger', sprintf('Le matricule %s est déjà attribué.', trim($donnees['matricule'])));
            } else {
                $agent = new Agent($donnees['nom'], $donnees['matricule']);
                $this->appliquer($agent, $form);
                $em->persist($agent);
                $em->flush();
                $this->addFlash('success', sprintf('Agent %s ajouté.', $agent->getNom()));

                return $this->redirectToRoute('app_presence_agents');
            }
        }

        return $this->render('presence/agents/formulaire.html.twig', ['form' => $form, 'agent' => null]);
    }

    #[Route('/{id}/modifier', name: 'app_presence_agent_modifier', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function modifier(Agent $agent, Request $request, EntityManagerInterface $em, AgentRepository $agents, ActivationTelephone $activation): Response
    {
        $form = $this->createForm(AgentType::class, [
            'nom'          => $agent->getNom(),
            'matricule'    => $agent->getMatricule(),
            'fonction'     => $agent->getFonction(),
            'service'      => $agent->getService(),
            'modePointage' => $agent->getModePointage(),
            'actif'        => $agent->isActif(),
            'salaireMensuel' => $agent->getSalaireMensuel() !== null ? (float) $agent->getSalaireMensuel() : null,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $matricule = trim($form->getData()['matricule']);
            $autre     = $agents->findOneBy(['matricule' => $matricule]);
            if ($autre !== null && $autre !== $agent) {
                $this->addFlash('danger', sprintf('Le matricule %s est déjà attribué à %s.', $matricule, $autre->getNom()));
            } else {
                $agent->setNom($form->getData()['nom'])->setMatricule($matricule);
                $this->appliquer($agent, $form);
                $em->flush();
                $this->retirerTelephoneSiPlusSmartphone($agent, $activation);
                $this->addFlash('success', sprintf('Fiche de %s enregistrée.', $agent->getNom()));

                return $this->redirectToRoute('app_presence_agents');
            }
        }

        return $this->render('presence/agents/formulaire.html.twig', ['form' => $form, 'agent' => $agent]);
    }

    #[Route('/{id}/basculer-actif', name: 'app_presence_agent_basculer', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function basculerActif(Agent $agent, Request $request, EntityManagerInterface $em, ActivationTelephone $activation): Response
    {
        if (!$this->isCsrfTokenValid('basculer_agent_' . $agent->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Jeton de sécurité invalide, recommencez.');

            return $this->redirectToRoute('app_presence_agents');
        }

        $agent->setActif(!$agent->isActif());
        $em->flush();
        $this->retirerTelephoneSiPlusSmartphone($agent, $activation);
        $this->addFlash('success', sprintf('%s est maintenant %s.', $agent->getNom(), $agent->isActif() ? 'actif' : 'désactivé'));

        return $this->redirectToRoute('app_presence_agents');
    }

    #[Route('/import', name: 'app_presence_agents_import', methods: ['GET', 'POST'])]
    public function import(Request $request, ImportAgents $import): Response
    {
        $rapport = null;

        if ($request->isMethod('POST')) {
            $fichier = $request->files->get('fichier');
            if (!$this->isCsrfTokenValid('import_agents', (string) $request->request->get('_token'))) {
                $this->addFlash('danger', 'Jeton de sécurité invalide, recommencez.');
            } elseif (!$fichier instanceof UploadedFile || !$fichier->isValid()) {
                $this->addFlash('danger', 'Choisissez un fichier .xlsx ou .csv.');
            } else {
                $rapport = $import->importerFichier($fichier->getPathname(), $fichier->getClientOriginalName());
                if ($rapport['erreurs'] === []) {
                    $this->addFlash('success', sprintf('Import terminé : %d agent(s) créé(s), %d mis à jour.', $rapport['crees'], $rapport['misAJour']));
                }
            }
        }

        return $this->render('presence/agents/import.html.twig', ['rapport' => $rapport]);
    }

    #[Route('/import/modele.xlsx', name: 'app_presence_agents_modele', methods: ['GET'])]
    public function modele(ImportAgents $import): StreamedResponse
    {
        $classeur = $import->modele();

        return new StreamedResponse(static function () use ($classeur): void {
            (new Xlsx($classeur))->save('php://output');
        }, 200, [
            'Content-Type'        => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="modele_agents.xlsx"',
        ]);
    }

    private function appliquer(Agent $agent, FormInterface $form): void
    {
        $d = $form->getData();
        $fonction = trim((string) ($d['fonction'] ?? ''));
        $agent->setFonction($fonction !== '' ? $fonction : null)
              ->setService($d['service'] ?? null)
              ->setModePointage($d['modePointage'])
              ->setActif((bool) ($d['actif'] ?? false))
              ->setSalaireMensuel(isset($d['salaireMensuel']) ? (string) $d['salaireMensuel'] : null);
    }

    /** Un agent désactivé ou qui ne pointe plus par smartphone perd son téléphone. */
    private function retirerTelephoneSiPlusSmartphone(Agent $agent, ActivationTelephone $activation): void
    {
        if (!$agent->isActif() || $agent->getModePointage() !== Agent::MODE_SMARTPHONE) {
            $utilisateur = $this->getUser();
            if ($activation->revoquer($agent, $utilisateur instanceof User ? $utilisateur : null) > 0) {
                $this->addFlash('info', sprintf('Le téléphone de %s a été désactivé.', $agent->getNom()));
            }
        }
    }
}
