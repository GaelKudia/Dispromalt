<?php

namespace App\Controller;

use App\Entity\Agent;
use App\Entity\User;
use App\Exception\PresenceException;
use App\Repository\AgentRepository;
use App\Repository\ModificationPointageRepository;
use App\Service\Presence\BilanPresence;
use App\Service\Presence\CalendrierPresence;
use App\Service\Presence\CorrectionPointage;
use App\Service\Presence\ExportPresence;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Grille de pointage, bilans, retenues et export Excel du comptable désigné,
 * sur le modèle de la maquette (période du 26 au 25).
 */
#[Route('/presences')]
#[IsGranted('ROLE_GESTION_PRESENCE')]
class PresenceGrilleController extends AbstractController
{
    public function __construct(private readonly BilanPresence $bilans)
    {
    }

    #[Route('', name: 'app_presences', methods: ['GET'])]
    public function accueil(): Response
    {
        return $this->redirectToRoute('app_presence_grille');
    }

    #[Route('/grille', name: 'app_presence_grille', methods: ['GET'])]
    public function grille(Request $request): Response
    {
        return $this->render('presence/grille.html.twig', ['bilan' => $this->bilan($request)]);
    }

    #[Route('/grille/case', name: 'app_presence_grille_case', methods: ['POST'])]
    public function modifierCase(Request $request, AgentRepository $agents, CorrectionPointage $correction, CalendrierPresence $calendrier): JsonResponse
    {
        if (!$this->isCsrfTokenValid('grille_presence', (string) $request->request->get('_token'))) {
            return $this->json(['erreur' => 'Jeton de sécurité invalide : rechargez la page.'], 403);
        }

        $agent  = $agents->find($request->request->getInt('agent'));
        $jour   = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $request->request->get('jour'));
        $statut = (string) $request->request->get('statut', '');
        if ($agent === null || $jour === false) {
            return $this->json(['erreur' => 'Case introuvable.'], 404);
        }

        try {
            $pointage = $correction->definir($agent, $jour, $statut !== '' ? $statut : null, $this->utilisateur());
        } catch (PresenceException $e) {
            return $this->json(['erreur' => $e->getMessage()], 422);
        }

        if ($pointage !== null) {
            return $this->json(['statut' => $pointage->getStatut(), 'deduit' => false]);
        }

        // Case vidée : on renvoie ce qui s'affiche désormais (« A » déduit pour un jour passé, sinon rien).
        $periode = $calendrier->periodeContenant($jour);
        $case = $this->bilans->calculer($periode['mois'], $periode['annee'], $agent)['lignes'][0]['cases'][$jour->format('Y-m-d')];

        return $this->json(['statut' => $case['statut'], 'deduit' => $case['deduit']]);
    }

    #[Route('/grille/tous-presents', name: 'app_presence_grille_tous_presents', methods: ['POST'])]
    public function tousPresents(Request $request, CorrectionPointage $correction): Response
    {
        $jour = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $request->request->get('jour'));

        if (!$this->isCsrfTokenValid('grille_presence', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Jeton de sécurité invalide, recommencez.');
        } elseif ($jour === false) {
            $this->addFlash('danger', 'Date invalide.');
        } else {
            try {
                $n = $correction->marquerPresents($jour, $this->utilisateur());
                $this->addFlash('success', sprintf('%s : %d agent(s) sans pointage marqué(s) présent(s).', $jour->format('d/m/Y'), $n));
            } catch (PresenceException $e) {
                $this->addFlash('danger', $e->getMessage());
            }
        }

        return $this->redirectToRoute('app_presence_grille', $request->query->all());
    }

    #[Route('/bilan-individuel', name: 'app_presence_bilan_individuel', methods: ['GET'])]
    public function bilanIndividuel(Request $request, AgentRepository $agents, ModificationPointageRepository $modifications): Response
    {
        [$mois, $annee] = $this->moisAnnee($request);
        $liste = $agents->findBy([], ['nom' => 'ASC']);
        $agent = $agents->find($request->query->getInt('agent')) ?? ($liste[0] ?? null);

        $bilan = $agent !== null ? $this->bilans->calculer($mois, $annee, $agent) : null;

        return $this->render('presence/bilan_individuel.html.twig', [
            'bilan'         => $bilan ?? $this->bilans->calculer($mois, $annee),
            'ligne'         => $bilan['lignes'][0] ?? null,
            'agents'        => $liste,
            'agent'         => $agent,
            'modifications' => $agent !== null && $bilan !== null ? $modifications->pourAgentEtPeriode($agent, $bilan['debut'], $bilan['fin']) : [],
        ]);
    }

    #[Route('/bilan-general', name: 'app_presence_bilan_general', methods: ['GET'])]
    public function bilanGeneral(Request $request): Response
    {
        return $this->render('presence/bilan_general.html.twig', ['bilan' => $this->bilan($request)]);
    }

    #[Route('/retenues', name: 'app_presence_retenues', methods: ['GET'])]
    public function retenues(Request $request): Response
    {
        return $this->render('presence/retenues.html.twig', ['bilan' => $this->bilan($request)]);
    }

    #[Route('/export.xlsx', name: 'app_presence_export', methods: ['GET'])]
    public function export(Request $request, ExportPresence $export): StreamedResponse
    {
        $bilan = $this->bilan($request);
        $classeur = $export->classeur($bilan);

        return new StreamedResponse(static function () use ($classeur): void {
            (new Xlsx($classeur))->save('php://output');
        }, 200, [
            'Content-Type'        => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => sprintf('attachment; filename="%s"', $export->nomFichier($bilan['mois'], $bilan['annee'])),
        ]);
    }

    /** @return array<string, mixed> */
    private function bilan(Request $request): array
    {
        return $this->bilans->calculer(...$this->moisAnnee($request));
    }

    /**
     * Mois et année demandés (?mois=&annee=), sinon la période de paie en cours.
     *
     * @return array{0: int, 1: int}
     */
    private function moisAnnee(Request $request): array
    {
        $courante = $this->bilans->periodeCourante();
        $mois  = $request->query->getInt('mois', $courante['mois']);
        $annee = $request->query->getInt('annee', $courante['annee']);

        if ($mois < 1 || $mois > 12 || $annee < 2020 || $annee > 2100) {
            return [$courante['mois'], $courante['annee']];
        }

        return [$mois, $annee];
    }

    private function utilisateur(): ?User
    {
        $u = $this->getUser();

        return $u instanceof User ? $u : null;
    }
}
