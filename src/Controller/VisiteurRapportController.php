<?php

namespace App\Controller;

use App\Entity\Visite;
use App\Repository\VisiteRepository;
use App\Service\Export\ExcelExporter;
use App\Service\Export\PdfExporter;
use App\Service\FiltreVisiteurs;
use App\Service\NotificationService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Visiteurs reçus : rapport (écran, PDF, Excel) et envoi du total au DG. */
#[Route('/dashboard/visiteurs')]
class VisiteurRapportController extends AbstractController
{
    private const ACCUEIL = "is_granted('ROLE_ACCUEIL') or is_granted('ROLE_RECEPTION')";
    private const LECTURE = self::ACCUEIL . " or is_granted('ROLE_DG')";

    /** Au-delà, le PDF devient trop lourd à générer ; l'Excel reste complet. */
    private const MAX_LIGNES_PDF = 1000;

    public function __construct(private readonly VisiteRepository $visites)
    {
    }

    #[Route('/rapport', name: 'app_visiteurs_rapport', methods: ['GET'])]
    #[IsGranted(new Expression(self::LECTURE))]
    public function rapport(Request $request): Response
    {
        $filtre = FiltreVisiteurs::depuis($request->query);

        return $this->render('rapport/visiteurs.html.twig', $this->synthese($filtre) + [
            'liste'            => $this->visites->pageRecus($filtre, $request->query->getInt('page_visiteurs', 1)),
            'societesConnues'  => $this->visites->societesConnues(),
        ]);
    }

    #[Route('/rapport/{format}', name: 'app_visiteurs_export', methods: ['GET'], requirements: ['format' => 'pdf|excel'])]
    #[IsGranted(new Expression(self::LECTURE))]
    public function export(string $format, Request $request, PdfExporter $pdf, ExcelExporter $excel): Response
    {
        $filtre    = FiltreVisiteurs::depuis($request->query);
        $synthese  = $this->synthese($filtre);
        $reference = 'RAP-VIS-' . (new \DateTime())->format('Ymd-His');
        $titre     = 'Rapport des visiteurs reçus';
        $fichier   = 'Visiteurs_recus_' . (new \DateTime())->format('Ymd-His');
        $auteur    = $this->getUser()->getUserIdentifier();

        if ($format === 'pdf') {
            return $pdf->reponse('pdf/visiteurs_rapport.html.twig', $synthese + [
                'visiteurs' => $this->visites->recus($filtre, self::MAX_LIGNES_PDF),
                'titre'     => $titre,
                'reference' => $reference,
                'edite'     => ['par' => $auteur, 'le' => new \DateTime()],
            ], $fichier . '.pdf', sprintf('Dispromalt — %s — Réf. %s', $titre, $reference));
        }

        $repartition = static fn (string $nom, array $lignes): array => [
            'nom'      => 'Par ' . $nom,
            'titre'    => 'Répartition par ' . $nom,
            'colonnes' => [
                ['libelle' => ucfirst($nom), 'largeur' => 36],
                ['libelle' => 'Visiteurs reçus', 'format' => 'int', 'largeur' => 18, 'total' => true],
            ],
            'lignes'   => array_map(static fn (array $l): array => [$l['libelle'], $l['nb']], $lignes),
        ];

        return $excel->reponse($titre, [
            'Référence' => $reference,
            'Période'   => $filtre->periode(),
            'Filtres'   => $filtre->criteres(),
            'Total'     => $synthese['total']['recus'] . ' visiteur(s) reçu(s)',
            'Édité par' => $auteur . ' le ' . (new \DateTime())->format('d/m/Y H:i'),
        ], [
            [
                'nom'      => 'Visiteurs',
                'titre'    => 'Liste des visiteurs reçus',
                'colonnes' => [
                    ['libelle' => 'Arrivée', 'format' => 'datetime', 'largeur' => 18],
                    ['libelle' => 'Visiteur', 'largeur' => 28],
                    ['libelle' => 'Société', 'largeur' => 26],
                    ['libelle' => 'Département visité', 'largeur' => 22],
                    ['libelle' => 'Motif', 'largeur' => 36],
                    ['libelle' => 'Téléphone', 'largeur' => 18],
                    ['libelle' => 'Statut', 'largeur' => 12],
                ],
                'lignes'   => array_map(static fn (Visite $v): array => [
                    $v->getDateArrivee(), $v->getNomVisiteur(), $v->getSociete(), $v->getDepartement(),
                    $v->getMotif(), $v->getTelephone(), $v->getStatut() === 'VALIDE' ? 'Présent' : 'Sorti',
                ], $this->visites->recus($filtre)),
            ],
            $repartition('société', $synthese['parSociete']),
            $repartition('département', $synthese['parDepartement']),
        ], $fichier . '.xlsx', $auteur);
    }

    #[Route('/envoyer-dg', name: 'app_visiteurs_envoyer_dg', methods: ['POST'])]
    #[IsGranted(new Expression(self::ACCUEIL))]
    public function envoyerAuDg(Request $request, NotificationService $notifications): Response
    {
        if (!$this->isCsrfTokenValid('visiteurs_envoyer_dg', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide.');
        }

        $filtre  = FiltreVisiteurs::depuis($request->request)->pourEnvoi();
        $total   = $this->visites->compterRecus($filtre);
        $message = sprintf(
            '%1$s : %2$d visiteur%3$s reçu%3$s, %4$d société%5$s représentée%5$s.',
            ucfirst($filtre->periode()),
            $total['recus'],
            $total['recus'] > 1 ? 's' : '',
            $total['societes'],
            $total['societes'] > 1 ? 's' : ''
        );

        $envoyes = $notifications->notifyRoles(
            ['ROLE_DG'],
            '👥 Visiteurs reçus',
            $message,
            'info',
            $this->generateUrl('app_visiteurs_rapport', $filtre->parametres())
        );

        $envoyes > 0
            ? $this->addFlash('success', '✅ Rapport envoyé au DG. ' . $message)
            : $this->addFlash('danger', '❌ Aucun compte DG actif : le rapport n\'a pas été envoyé.');

        return $this->redirectToRoute('app_dashboard', ['tab' => 'historique'] + $filtre->parametres());
    }

    /** @return array<string, mixed> */
    private function synthese(FiltreVisiteurs $filtre): array
    {
        return [
            'filtre'         => $filtre,
            'total'          => $this->visites->compterRecus($filtre),
            'parSociete'     => $this->visites->repartition($filtre, 'societe', 'Sans société'),
            'parDepartement' => $this->visites->repartition($filtre, 'departement', 'Non précisé'),
        ];
    }
}
