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
use App\Service\Presence\ValidationPresence;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Grille de pointage, bilans, retenues et export Excel, sur le modèle de la maquette
 * (période du 26 au 25), et circuit de validation de la période.
 *
 *  - comptable désigné (ROLE_GESTION_PRESENCE) : tout, montants compris ; corrige et soumet ;
 *  - coordonnateur (ROLE_COORDON) : présences seulement, sans salaires ni retenues ;
 *    valide la période ou la renvoie au comptable ;
 *  - administrateur : rouvre une période validée.
 */
#[Route('/presences')]
#[IsGranted(new Expression("is_granted('ROLE_GESTION_PRESENCE') or is_granted('ROLE_COORDON')"))]
class PresenceGrilleController extends AbstractController
{
    public function __construct(
        private readonly BilanPresence $bilans,
        private readonly ValidationPresence $validation,
    ) {
    }

    #[Route('', name: 'app_presences', methods: ['GET'])]
    public function accueil(): Response
    {
        return $this->redirectToRoute('app_presence_grille');
    }

    #[Route('/grille', name: 'app_presence_grille', methods: ['GET'])]
    public function grille(Request $request): Response
    {
        return $this->rendre('presence/grille.html.twig', ['bilan' => $this->bilan($request)]);
    }

    #[Route('/grille/case', name: 'app_presence_grille_case', methods: ['POST'])]
    #[IsGranted('ROLE_GESTION_PRESENCE')]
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
    #[IsGranted('ROLE_GESTION_PRESENCE')]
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

        return $this->rendre('presence/bilan_individuel.html.twig', [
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
        return $this->rendre('presence/bilan_general.html.twig', ['bilan' => $this->bilan($request)]);
    }

    #[Route('/retenues', name: 'app_presence_retenues', methods: ['GET'])]
    #[IsGranted('ROLE_GESTION_PRESENCE')]
    public function retenues(Request $request): Response
    {
        return $this->rendre('presence/retenues.html.twig', ['bilan' => $this->bilan($request)]);
    }

    #[Route('/export.xlsx', name: 'app_presence_export', methods: ['GET'])]
    public function export(Request $request, ExportPresence $export): StreamedResponse
    {
        $bilan = $this->bilan($request);
        // Le coordonnateur reçoit les présences seulement, sans salaires ni retenues.
        $classeur = $export->classeur($bilan, $this->isGranted('ROLE_GESTION_PRESENCE'));

        return new StreamedResponse(static function () use ($classeur): void {
            (new Xlsx($classeur))->save('php://output');
        }, 200, [
            'Content-Type'        => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => sprintf('attachment; filename="%s"', $export->nomFichier($bilan['mois'], $bilan['annee'])),
        ]);
    }

    #[Route('/periode/soumettre', name: 'app_presence_periode_soumettre', methods: ['POST'])]
    #[IsGranted('ROLE_GESTION_PRESENCE')]
    public function soumettre(Request $request): Response
    {
        return $this->decision($request, fn (int $mois, int $annee) => $this->validation->soumettre($mois, $annee, $this->utilisateur()),
            'Période soumise au coordonnateur. Elle n\'est plus modifiable tant qu\'il ne l\'a pas renvoyée.');
    }

    #[Route('/periode/valider', name: 'app_presence_periode_valider', methods: ['POST'])]
    #[IsGranted('ROLE_COORDON')]
    public function valider(Request $request): Response
    {
        return $this->decision($request, fn (int $mois, int $annee) => $this->validation->valider($mois, $annee, $this->utilisateur()),
            'Période validée. Le comptable est prévenu.');
    }

    #[Route('/periode/renvoyer', name: 'app_presence_periode_renvoyer', methods: ['POST'])]
    #[IsGranted('ROLE_COORDON')]
    public function renvoyer(Request $request): Response
    {
        return $this->decision($request, fn (int $mois, int $annee) => $this->validation->renvoyer($mois, $annee, $this->utilisateur(), (string) $request->request->get('motif', '')),
            'Période renvoyée au comptable avec votre motif.');
    }

    #[Route('/periode/rouvrir', name: 'app_presence_periode_rouvrir', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function rouvrir(Request $request): Response
    {
        return $this->decision($request, fn (int $mois, int $annee) => $this->validation->rouvrir($mois, $annee, $this->utilisateur(), (string) $request->request->get('motif', '')),
            'Période rouverte : le comptable peut de nouveau la corriger.');
    }

    /** Traite un bouton du circuit de validation, puis revient sur la grille de la période. */
    private function decision(Request $request, callable $action, string $succes): Response
    {
        $mois  = $request->request->getInt('mois');
        $annee = $request->request->getInt('annee');

        if (!$this->isCsrfTokenValid('validation_periode', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Jeton de sécurité invalide, recommencez.');
        } elseif ($mois < 1 || $mois > 12 || $annee < 2020 || $annee > 2100) {
            $this->addFlash('danger', 'Période invalide.');
        } else {
            try {
                $action($mois, $annee);
                $this->addFlash('success', $succes);
            } catch (PresenceException $e) {
                $this->addFlash('danger', $e->getMessage());
            }
        }

        return $this->redirectToRoute('app_presence_grille', $mois >= 1 && $mois <= 12 ? ['mois' => $mois, 'annee' => $annee] : []);
    }

    /**
     * Rendu avec le contexte commun : état de validation de la période, droits de l'utilisateur.
     *
     * @param array<string, mixed> $parametres doit contenir « bilan »
     */
    private function rendre(string $vue, array $parametres): Response
    {
        $bilan = $parametres['bilan'];
        $validation = $this->validation->pour($bilan['mois'], $bilan['annee']);
        $gestion = $this->isGranted('ROLE_GESTION_PRESENCE');

        return $this->render($vue, $parametres + [
            'validation'     => $validation,
            'periodeTermine' => $this->validation->estTerminee($bilan['mois'], $bilan['annee']),
            'avecMontants'   => $gestion,
            'modifiable'     => $gestion && !($validation?->isVerrouillee() ?? false),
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
