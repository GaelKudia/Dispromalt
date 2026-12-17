<?php

namespace App\Controller;

use App\Entity\Devis;
use App\Form\DevisType;
use App\Service\WorkflowNotifier;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * DevisController — création + aperçu uniquement.
 * Le reste (validation / décaissement / aiguillage) est dans DashboardController.
 */
class DevisController extends AbstractController
{
    // ============================================================
    // 1. FORMULAIRE DE CRÉATION
    // ============================================================
    #[Route('/dashboard/devis/nouveau', name: 'app_devis_nouveau')]
    public function nouveauDevis(Request $request): Response
    {
        if ($this->sansServiceNiChef()) {
            return $this->refuserSansService();
        }

        $devis = new Devis();
        $form  = $this->createForm(DevisType::class, $devis);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entete = $form->has('entete') ? ($form->get('entete')->getData() ?? '') : '';

            // ✅ Récupération du délai de travaux (jours)
            $delaiJours = 0;
            if ($form->has('delaiJours')) {
                $delaiJours = (int) $form->get('delaiJours')->getData();
            }

            // ✅ On stocke TOUT en session (y compris le délai)
            $request->getSession()->set('devis_brouillon', [
                'entete'      => $entete !== '' ? $entete : 'Nouveau Devis',
                'description' => $devis->getDescription(),
                'montant'     => $devis->getMontant(),
                'devise'      => $form->has('devise')
                                    ? ($form->get('devise')->getData() ?? 'USD')
                                    : 'USD',
                'delaiJours'  => $delaiJours,
            ]);

            return $this->redirectToRoute('app_devis_apercu');
        }

        return $this->render('dashboard/devis_form.html.twig', [
            'form' => $form->createView(),
        ]);
    }

    // ============================================================
    // 2. APERÇU + ENREGISTREMENT DÉFINITIF
    // ============================================================
    #[Route('/dashboard/devis/apercu', name: 'app_devis_apercu')]
    public function apercuDevis(Request $request, EntityManagerInterface $em, WorkflowNotifier $workflowNotifier): Response
    {
        if ($this->sansServiceNiChef()) {
            return $this->refuserSansService();
        }

        $sessionData = $request->getSession()->get('devis_brouillon');
        if (!$sessionData) {
            return $this->redirectToRoute('app_devis_nouveau');
        }

        if ($request->isMethod('POST')) {
            $devis = new Devis();

            if (method_exists($devis, 'setEntete')) {
                $devis->setEntete($sessionData['entete'] ?? 'Nouveau Devis');
            }

            $devis->setDescription($sessionData['description']);
            $devis->setMontant((float) $sessionData['montant']);
            $devis->setMontantInitial((string) $sessionData['montant']);
            $devis->setDevise($sessionData['devise'] ?? 'USD');
            $devis->setCreatedAt(new \DateTime());
            $devis->setUser($this->getUser());
            $devis->setCreatedBy($this->getUser()->getUserIdentifier());
            // Un chef de service ne valide pas son propre devis : il part directement au coordonnateur.
            $emetteurEstChef = $this->getUser()->isChefService();
            $devis->setStatut($emetteurEstChef ? Devis::STATUT_VALIDE_CHEF : Devis::STATUT_ATTENTE_CHEF);

            // ✅ On injecte le délai dans la description (workaround actuel)
            $delaiJours = (int) ($sessionData['delaiJours'] ?? 0);
            if ($delaiJours > 0) {
                $description = rtrim((string) $devis->getDescription());
                $devis->setDescription($description . "\n[DELAI:" . $delaiJours . "]");
            }

            $em->persist($devis);
            $em->flush();

            $request->getSession()->remove('devis_brouillon');
            $this->addFlash('success', '🚀 Votre devis a été envoyé au circuit de validation.');
            if (!$emetteurEstChef && $workflowNotifier->chefsDuService($this->getUser()->getService()?->getNom()) === []) {
                $this->addFlash('warning', WorkflowNotifier::AVERTISSEMENT_SANS_CHEF);
            }

            return $this->redirectToRoute('app_dashboard');
        }

        return $this->render('dashboard/devis_apercu.html.twig', [
            'devis' => $sessionData,
        ]);
    }

    /** Sans service, aucun chef ne verrait le devis (celui d'un chef part, lui, au coordonnateur). */
    private function sansServiceNiChef(): bool
    {
        $auteur = $this->getUser();

        return $auteur->getService() === null && !$auteur->isChefService();
    }

    private function refuserSansService(): Response
    {
        $this->addFlash('danger', WorkflowNotifier::REFUS_SANS_SERVICE);

        return $this->redirectToRoute('app_dashboard');
    }
}
