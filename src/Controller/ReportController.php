<?php

namespace App\Controller;

use App\Entity\Devis;
use App\Repository\DemandeRepository;
use App\Repository\DevisRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class ReportController extends AbstractController
{
    // ─────────────────────────────────────────────────────────────
    //  PDF — vue HTML imprimable (Ctrl+P → Enregistrer en PDF)
    // ─────────────────────────────────────────────────────────────
    #[Route('/rapport/pdf', name: 'app_rapport_pdf', methods: ['GET'])]
    #[IsGranted('ROLE_COMPTA')]
    public function pdf(
        Request $request,
        DemandeRepository $demandeRepo,
        DevisRepository $devisRepo
    ): Response {
        $type      = $request->query->get('type', 'demandes');
        $dateDebut = $request->query->get('date_debut', (new \DateTime('first day of this month'))->format('Y-m-d'));
        $dateFin   = $request->query->get('date_fin',   (new \DateTime('today'))->format('Y-m-d'));

        [$title, $rows, $columns] = $this->collectData($type, $dateDebut, $dateFin, $demandeRepo, $devisRepo);

        return $this->render('rapport/print.html.twig', [
            'title'      => $title,
            'type'       => $type,
            'date_debut' => $dateDebut,
            'date_fin'   => $dateFin,
            'rows'       => $rows,
            'columns'    => $columns,
        ]);
    }

    // ─────────────────────────────────────────────────────────────
    //  EXCEL — fichier CSV (ouvrable directement dans Excel)
    // ─────────────────────────────────────────────────────────────
    #[Route('/rapport/excel', name: 'app_rapport_excel', methods: ['GET'])]
    #[IsGranted('ROLE_COMPTA')]
    public function excel(
        Request $request,
        DemandeRepository $demandeRepo,
        DevisRepository $devisRepo
    ): Response {
        $type      = $request->query->get('type', 'demandes');
        $dateDebut = $request->query->get('date_debut', (new \DateTime('first day of this month'))->format('Y-m-d'));
        $dateFin   = $request->query->get('date_fin',   (new \DateTime('today'))->format('Y-m-d'));

        [$title, $rows, $columns] = $this->collectData($type, $dateDebut, $dateFin, $demandeRepo, $devisRepo);

        // CSV avec séparateur ";" (Excel FR) + BOM UTF-8
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, array_values($columns), ';');
        foreach ($rows as $row) {
            $line = [];
            foreach (array_keys($columns) as $key) {
                $line[] = $row[$key] ?? '';
            }
            fputcsv($handle, $line, ';');
        }
        rewind($handle);
        $csv = "\xEF\xBB\xBF" . stream_get_contents($handle);
        fclose($handle);

        $response = new Response($csv);
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set(
            'Content-Disposition',
            $response->headers->makeDisposition(
                ResponseHeaderBag::DISPOSITION_ATTACHMENT,
                sprintf('rapport_%s_%s_%s.csv', $type, $dateDebut, $dateFin)
            )
        );
        return $response;
    }

    // ─────────────────────────────────────────────────────────────
    //  COLLECTE DES DONNÉES selon le type
    // ─────────────────────────────────────────────────────────────
    private function collectData(
        string $type,
        string $dateDebut,
        string $dateFin,
        DemandeRepository $demandeRepo,
        DevisRepository $devisRepo
    ): array {
        $start = new \DateTime($dateDebut . ' 00:00:00');
        $end   = new \DateTime($dateFin   . ' 23:59:59');

        $rows    = [];
        $columns = [];
        $title   = 'Rapport';

        if ($type === 'demandes') {
            $data = $demandeRepo->createQueryBuilder('d')
                ->where('d.createdAt BETWEEN :s AND :e')
                ->setParameter('s', $start)
                ->setParameter('e', $end)
                ->orderBy('d.id', 'DESC')
                ->getQuery()->getResult();

            $columns = [
                'id'          => 'Réf.',
                'departement' => 'Service',
                'materiel'    => 'Article',
                'quantite'    => 'Qté',
                'statut'      => 'Statut',
            ];
            foreach ($data as $d) {
                $rows[] = [
                    'id'          => '#DEM-' . $d->getId(),
                    'departement' => $d->getDepartement(),
                    'materiel'    => $d->getMateriel(),
                    'quantite'    => $d->getQuantite() ?? 1,
                    'statut'      => $d->getStatut(),
                ];
            }
            $title = 'Rapport des demandes';

        } elseif ($type === 'devis') {
            $data = $devisRepo->createQueryBuilder('d')
                ->where('d.createdAt BETWEEN :s AND :e')
                ->setParameter('s', $start)
                ->setParameter('e', $end)
                ->orderBy('d.id', 'DESC')
                ->getQuery()->getResult();

            $columns = [
                'id'        => 'N°',
                'createdBy' => 'Émetteur',
                'montant'   => 'Montant',
                'devise'    => 'Devise',
                'statut'    => 'Statut',
                'createdAt' => 'Date',
            ];
            foreach ($data as $d) {
                $rows[] = [
                    'id'        => '#' . $d->getId(),
                    'createdBy' => $d->getCreatedBy(),
                    'montant'   => number_format((float) $d->getMontant(), 2, ',', ' '),
                    'devise'    => $d->getDevise(),
                    'statut'    => $d->getStatut(),
                    'createdAt' => $d->getCreatedAt() ? $d->getCreatedAt()->format('d/m/Y') : '—',
                ];
            }
            $title = 'Rapport des devis';

        } elseif ($type === 'decaissements') {
            $data = $devisRepo->createQueryBuilder('d')
                ->leftJoin('d.decaissePar', 'dp')->addSelect('dp')
                ->where('d.statut = :st')
                ->setParameter('st', Devis::STATUT_DECAISSE)
                ->andWhere('d.dateDecaissement BETWEEN :s AND :e')
                ->setParameter('s', $start)
                ->setParameter('e', $end)
                ->orderBy('d.dateDecaissement', 'DESC')
                ->getQuery()->getResult();

            $columns = [
                'id'          => '#',
                'date'        => 'Date décaissement',
                'createdBy'   => 'Émetteur',
                'montant'     => 'Montant',
                'devise'      => 'Devise',
                'decaissePar' => 'Décaissé par',
            ];
            foreach ($data as $d) {
                $rows[] = [
                    'id'          => '#' . $d->getId(),
                    'date'        => $d->getDateDecaissement() ? $d->getDateDecaissement()->format('d/m/Y') : '—',
                    'createdBy'   => $d->getCreatedBy(),
                    'montant'     => number_format((float) $d->getMontant(), 2, ',', ' '),
                    'devise'      => $d->getDevise(),
                    'decaissePar' => $d->getDecaissePar() ? $d->getDecaissePar()->getUserIdentifier() : '—',
                ];
            }
            $title = 'Rapport des décaissements';
        }

        return [$title, $rows, $columns];
    }
}