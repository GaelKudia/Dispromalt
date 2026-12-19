<?php

namespace App\Controller;

use App\Entity\Demande;
use App\Entity\Devis;
use App\Repository\DemandeRepository;
use App\Repository\DevisRepository;
use App\Service\Export\ExcelExporter;
use App\Service\Export\PdfExporter;
use App\Service\PeriodeRapport;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Rapports des demandes, des devis et des décaissements (?type=), en PDF et en Excel.
 * Le magasin n'a accès qu'aux demandes : les montants sont réservés à la comptabilité et à la direction.
 */
#[IsGranted(new Expression("is_granted('ROLE_COMPTA') or is_granted('ROLE_DG') or is_granted('ROLE_STOCK')"))]
class ReportController extends AbstractController
{
    private const TITRES = [
        'demandes'      => 'Rapport des demandes',
        'devis'         => 'Rapport des devis',
        'decaissements' => 'Rapport des décaissements',
    ];

    public function __construct(
        private DemandeRepository $demandes,
        private DevisRepository $devis,
    ) {
    }

    #[Route('/rapport/pdf', name: 'app_rapport_pdf', methods: ['GET'])]
    public function pdf(Request $request, PdfExporter $pdf): Response
    {
        $r = $this->rapport($request);

        return $pdf->reponse(
            'pdf/rapport.html.twig',
            $r + ['edite' => ['par' => $this->getUser()->getUserIdentifier(), 'le' => new \DateTime()]],
            $r['fichier'] . '.pdf',
            sprintf('Dispromalt — %s — %s', $r['titre'], $r['periode'])
        );
    }

    #[Route('/rapport/excel', name: 'app_rapport_excel', methods: ['GET'])]
    public function excel(Request $request, ExcelExporter $excel): Response
    {
        $r      = $this->rapport($request);
        $auteur = $this->getUser()->getUserIdentifier();

        return $excel->reponse(
            $r['titre'],
            ['Période' => $r['periode']]
                + ($r['totaux'] ? ['Total' => $r['totaux']] : [])
                + ['Édité par' => $auteur . ' le ' . (new \DateTime())->format('d/m/Y H:i')],
            [['nom' => $r['titre'], 'titre' => $r['titre'], 'colonnes' => $r['colonnes'], 'lignes' => $r['lignes']]],
            $r['fichier'] . '.xlsx',
            $auteur
        );
    }

    /** @return array{titre: string, periode: string, fichier: string, totaux: string, colonnes: array, lignes: array} */
    private function rapport(Request $request): array
    {
        $type = (string) $request->query->get('type', 'demandes');
        if (!isset(self::TITRES[$type])) {
            throw $this->createNotFoundException('Rapport inconnu.');
        }
        if ($type !== 'demandes' && !$this->isGranted('ROLE_COMPTA') && !$this->isGranted('ROLE_DG')) {
            throw $this->createAccessDeniedException();
        }

        $periode = PeriodeRapport::depuis($request->query);
        [$colonnes, $lignes, $sommes] = match ($type) {
            'demandes'      => $this->lignesDemandes($periode),
            'devis'         => $this->lignesDevis($periode),
            'decaissements' => $this->lignesDecaissements($periode),
        };

        $totaux = [];
        foreach ($sommes as $devise => $somme) {
            $totaux[] = number_format($somme, 2, ',', ' ') . ' ' . $devise;
        }

        return [
            'titre'    => self::TITRES[$type],
            'periode'  => $periode->libelle(),
            'fichier'  => sprintf('rapport_%s_%s', $type, $periode->suffixe()),
            'totaux'   => implode(' · ', $totaux),
            'colonnes' => $colonnes,
            'lignes'   => $lignes,
        ];
    }

    private function lignesDemandes(PeriodeRapport $periode): array
    {
        $colonnes = [
            ['libelle' => 'Réf.', 'largeur' => 11],
            ['libelle' => 'Date', 'format' => 'datetime', 'largeur' => 17],
            ['libelle' => 'Service', 'largeur' => 18],
            ['libelle' => 'Origine', 'largeur' => 18],
            ['libelle' => 'Article', 'largeur' => 50],
            ['libelle' => 'Qté', 'format' => 'int', 'largeur' => 8],
            ['libelle' => 'Destination', 'largeur' => 18],
            ['libelle' => 'Statut', 'largeur' => 20],
        ];
        $lignes = array_map(static fn (Demande $d): array => [
            '#DEM-' . $d->getId(), $d->getCreatedAt(), $d->getDepartement(), $d->getLocalisation() ?: '—', $d->getMateriel(),
            $d->getQuantite() ?? 1, $d->getDestination() ?: '—', $d->getStatut(),
        ], $this->chercher($this->demandes, 'createdAt', $periode));

        return [$colonnes, $lignes, []];
    }

    private function lignesDevis(PeriodeRapport $periode): array
    {
        $devis = $this->chercher($this->devis, 'createdAt', $periode);
        $colonnes = [
            ['libelle' => 'N°', 'largeur' => 8],
            ['libelle' => 'Date', 'format' => 'date', 'largeur' => 12],
            ['libelle' => 'Émetteur', 'largeur' => 32],
            ['libelle' => 'Montant', 'format' => 'montant', 'largeur' => 16],
            ['libelle' => 'Devise', 'largeur' => 8],
            ['libelle' => 'Statut', 'largeur' => 36],
        ];
        $lignes = array_map(static fn (Devis $d): array => [
            '#' . $d->getId(), $d->getCreatedAt(), $d->getCreatedBy(), $d->getMontant(), $d->getDevise(), $d->getStatutLibelle(),
        ], $devis);

        return [$colonnes, $lignes, $this->sommes($devis)];
    }

    private function lignesDecaissements(PeriodeRapport $periode): array
    {
        $devis = $this->chercher($this->devis, 'dateDecaissement', $periode, Devis::STATUT_DECAISSE);
        $colonnes = [
            ['libelle' => 'N°', 'largeur' => 8],
            ['libelle' => 'Date décaissement', 'format' => 'datetime', 'largeur' => 18],
            ['libelle' => 'Émetteur', 'largeur' => 32],
            ['libelle' => 'Montant', 'format' => 'montant', 'largeur' => 16],
            ['libelle' => 'Devise', 'largeur' => 8],
            ['libelle' => 'Décaissé par', 'largeur' => 32],
        ];
        $lignes = array_map(static fn (Devis $d): array => [
            '#' . $d->getId(), $d->getDateDecaissement(), $d->getCreatedBy(), $d->getMontant(), $d->getDevise(),
            $d->getDecaissePar()?->getUserIdentifier() ?? '—',
        ], $devis);

        return [$colonnes, $lignes, $this->sommes($devis)];
    }

    private function chercher(DemandeRepository|DevisRepository $depot, string $champ, PeriodeRapport $periode, ?string $statut = null): array
    {
        $qb = $depot->createQueryBuilder('d')->orderBy('d.' . $champ, 'DESC')->addOrderBy('d.id', 'DESC');
        if ($periode->du) {
            $qb->andWhere("d.$champ >= :du")->setParameter('du', $periode->du);
        }
        if ($periode->au) {
            $qb->andWhere("d.$champ < :au")->setParameter('au', $periode->au->modify('+1 day'));
        }
        if ($statut !== null) {
            $qb->andWhere('d.statut = :statut')->setParameter('statut', $statut);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Une somme par devise : on n'additionne jamais des dollars et des francs.
     *
     * @param Devis[] $devis
     * @return array<string, float>
     */
    private function sommes(array $devis): array
    {
        $sommes = [];
        foreach ($devis as $d) {
            $sommes[$d->getDevise()] = ($sommes[$d->getDevise()] ?? 0.0) + (float) $d->getMontant();
        }

        return $sommes;
    }
}
