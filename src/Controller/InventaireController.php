<?php

namespace App\Controller;

use App\Entity\Inventaire;
use App\Exception\StockException;
use App\Repository\InventaireRepository;
use App\Service\Export\ExcelExporter;
use App\Service\Export\PdfExporter;
use App\Service\InventaireService;
use App\Service\StockEtatService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Inventaire physique : ouverture du stock initial et inventaires périodiques.
 *
 *  Comptable (ROLE_COMPTA)        : ouvre l'inventaire, contrôle les écarts, exporte le PV
 *  Comptable ou magasinier        : saisit le comptage (feuille de comptage)
 *  Chef comptable / adjoint / admin : valide (irréversible)
 */
#[Route('/dashboard/inventaire')]
class InventaireController extends AbstractController
{
    private const SAISIE     = "is_granted('ROLE_COMPTA') or is_granted('ROLE_STOCK')";
    private const VALIDATION = "is_granted('ROLE_CHEF_COMPTA') or is_granted('ROLE_ADJOINT_CHEF_COMPTA') or is_granted('ROLE_ADMIN')";

    public function __construct(
        private InventaireService $service,
        private InventaireRepository $repo,
        private StockEtatService $etat
    ) {}

    #[Route('', name: 'app_inventaire_index', methods: ['GET'])]
    #[IsGranted(new Expression(self::SAISIE))]
    public function index(): Response
    {
        return $this->render('stock/inventaire_index.html.twig', [
            'inventaires' => $this->repo->findAllRecents(),
            'enCours'     => $this->repo->findEnCours(),
            'ouverture'   => $this->etat->ouverture(),
        ]);
    }

    #[Route('/nouveau', name: 'app_inventaire_nouveau', methods: ['POST'])]
    #[IsGranted('ROLE_COMPTA')]
    public function nouveau(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('inventaire_nouveau', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', '❌ Jeton de sécurité invalide, rechargez la page.');
            return $this->redirectToRoute('app_inventaire_index');
        }

        $date = \DateTime::createFromFormat('!Y-m-d', (string) $request->request->get('date_inventaire'));
        if (!$date) {
            $this->addFlash('danger', '❌ Date de comptage invalide.');
            return $this->redirectToRoute('app_inventaire_index');
        }

        try {
            $inv = $this->service->creer(
                (string) $request->request->get('type'),
                $date,
                $request->request->getBoolean('comptage_aveugle'),
                (string) $request->request->get('commentaire', ''),
                $this->getUser()
            );
        } catch (StockException $e) {
            $this->addFlash('danger', '❌ ' . $e->getMessage());
            return $this->redirectToRoute('app_inventaire_index');
        }

        $this->addFlash('success', sprintf(
            '📋 Inventaire %s ouvert : %d lignes à compter. Les mouvements de stock sont gelés jusqu\'à sa validation.',
            $inv->getNumero(),
            $inv->getNbLignes()
        ));
        return $this->redirectToRoute('app_inventaire_show', ['id' => $inv->getId()]);
    }

    #[Route('/{id}', name: 'app_inventaire_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    #[IsGranted(new Expression(self::SAISIE))]
    public function show(Inventaire $inventaire, Request $request): Response
    {
        // Vue « contrôle » (système / compté / écart) réservée à la comptabilité ;
        // en comptage aveugle, la vue de saisie ne montre pas la quantité du système.
        $controle = $request->query->get('vue') === 'controle' && $this->isGranted('ROLE_COMPTA');

        return $this->render('stock/inventaire_show.html.twig', [
            'inv'           => $inventaire,
            'vueControle'   => $controle || !$inventaire->isBrouillon(),
            'voirSysteme'   => $controle || !$inventaire->isBrouillon() || !$inventaire->isComptageAveugle(),
            'peutValider'   => $this->isGranted(new Expression(self::VALIDATION)),
            'categories'    => array_values(array_unique(array_filter(
                $inventaire->getLignes()->map(fn ($l) => $l->getCategorie())->toArray()
            ))),
        ]);
    }

    #[Route('/{id}/comptage', name: 'app_inventaire_comptage', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[IsGranted(new Expression(self::SAISIE))]
    public function comptage(Inventaire $inventaire, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('inventaire_comptage_' . $inventaire->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('danger', '❌ Jeton de sécurité invalide, rechargez la page.');
            return $this->redirectToRoute('app_inventaire_show', ['id' => $inventaire->getId()]);
        }

        try {
            $n = $this->service->compter(
                $inventaire,
                $request->request->all('qte'),
                $request->request->all('obs'),
                $this->getUser()
            );
            $this->addFlash('success', sprintf(
                '💾 Comptage enregistré (%d ligne(s) modifiée(s)) — %d / %d lignes comptées.',
                $n,
                $inventaire->getNbComptees(),
                $inventaire->getNbLignes()
            ));
        } catch (StockException $e) {
            $this->addFlash('danger', '❌ ' . $e->getMessage());
        }

        return $this->redirectToRoute('app_inventaire_show', [
            'id'  => $inventaire->getId(),
            'vue' => $request->request->get('vue') === 'controle' ? 'controle' : null,
        ]);
    }

    #[Route('/{id}/valider', name: 'app_inventaire_valider', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[IsGranted(new Expression(self::VALIDATION))]
    public function valider(Inventaire $inventaire, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('inventaire_valider_' . $inventaire->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('danger', '❌ Jeton de sécurité invalide, rechargez la page.');
            return $this->redirectToRoute('app_inventaire_show', ['id' => $inventaire->getId(), 'vue' => 'controle']);
        }

        try {
            $this->service->valider($inventaire, $this->getUser());
        } catch (StockException $e) {
            $this->addFlash('danger', '❌ ' . $e->getMessage());
            return $this->redirectToRoute('app_inventaire_show', ['id' => $inventaire->getId(), 'vue' => 'controle']);
        }

        $this->addFlash('success', $inventaire->isOuverture()
            ? sprintf('✅ Inventaire %s validé : le stock initial est fixé au %s. Les fiches de stock partent désormais de cette date.',
                $inventaire->getNumero(), $inventaire->getDateValidation()->format('d/m/Y H:i'))
            : sprintf('✅ Inventaire %s validé : %d écart(s) passé(s) en ajustement au journal.',
                $inventaire->getNumero(), $inventaire->getNbEcarts()));

        return $this->redirectToRoute('app_inventaire_show', ['id' => $inventaire->getId()]);
    }

    #[Route('/{id}/annuler', name: 'app_inventaire_annuler', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_COMPTA')]
    public function annuler(Inventaire $inventaire, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('inventaire_annuler_' . $inventaire->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('danger', '❌ Jeton de sécurité invalide, rechargez la page.');
            return $this->redirectToRoute('app_inventaire_show', ['id' => $inventaire->getId()]);
        }

        try {
            $this->service->annuler($inventaire, $this->getUser(), (string) $request->request->get('motif', ''));
        } catch (StockException $e) {
            $this->addFlash('danger', '❌ ' . $e->getMessage());
            return $this->redirectToRoute('app_inventaire_show', ['id' => $inventaire->getId()]);
        }

        $this->addFlash('warning', '🚫 Inventaire ' . $inventaire->getNumero() . ' annulé : les mouvements de stock sont de nouveau autorisés.');
        return $this->redirectToRoute('app_inventaire_index');
    }

    // ─────────────────────────────────────────────────────────────
    //  DOCUMENTS
    // ─────────────────────────────────────────────────────────────

    /** Feuille de comptage à imprimer (respecte le comptage aveugle). */
    #[Route('/{id}/feuille-comptage', name: 'app_inventaire_feuille', methods: ['GET'], requirements: ['id' => '\d+'])]
    #[IsGranted(new Expression(self::SAISIE))]
    public function feuille(Inventaire $inventaire, PdfExporter $pdf): Response
    {
        return $pdf->reponse(
            'pdf/inventaire_feuille.html.twig',
            ['inv' => $inventaire, 'voirSysteme' => !$inventaire->isComptageAveugle(), 'edite' => $this->edition()],
            sprintf('Feuille_comptage_%s.pdf', $inventaire->getNumero()),
            sprintf('Dispromalt — Feuille de comptage %s — éditée le %s', $inventaire->getNumero(), (new \DateTime())->format('d/m/Y H:i')),
            'portrait'
        );
    }

    /** Procès-verbal d'inventaire (document à annexer). */
    #[Route('/{id}/proces-verbal', name: 'app_inventaire_pv', methods: ['GET'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_COMPTA')]
    public function pv(Inventaire $inventaire, PdfExporter $pdf): Response
    {
        return $pdf->reponse(
            'pdf/inventaire_pv.html.twig',
            ['inv' => $inventaire, 'edite' => $this->edition()],
            sprintf('PV_inventaire_%s.pdf', $inventaire->getNumero()),
            sprintf('Dispromalt — PV d\'inventaire %s%s — édité le %s',
                $inventaire->getNumero(),
                $inventaire->isValide() ? '' : ($inventaire->isAnnule() ? ' (ANNULÉ)' : ' (PROJET non validé)'),
                (new \DateTime())->format('d/m/Y H:i')),
            'landscape'
        );
    }

    #[Route('/{id}/excel', name: 'app_inventaire_excel', methods: ['GET'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_COMPTA')]
    public function excel(Inventaire $inventaire, ExcelExporter $excel): Response
    {
        $lignes = [];
        foreach ($inventaire->getLignes() as $l) {
            $lignes[] = [
                $l->getPosition(), $l->getCategorie() ?? '—', $l->getDesignation(), $l->getVariante(),
                $l->getQuantiteSysteme(), $l->getQuantiteComptee(), $l->getEcart(),
                $l->getObservation() ?? '', $l->getComptePar()?->getUserIdentifier() ?? '', $l->getDateComptage(),
            ];
        }

        return $excel->reponse(
            'Procès-verbal d\'inventaire ' . $inventaire->getNumero(),
            $this->metaInventaire($inventaire),
            [[
                'nom'      => $inventaire->getNumero(),
                'titre'    => $inventaire->getTypeLibelle(),
                'colonnes' => [
                    ['libelle' => 'N°', 'format' => 'int', 'largeur' => 6],
                    ['libelle' => 'Catégorie', 'largeur' => 18],
                    ['libelle' => 'Article', 'largeur' => 28],
                    ['libelle' => 'Variante', 'largeur' => 28],
                    ['libelle' => 'Qté système', 'format' => 'int', 'largeur' => 12, 'total' => true],
                    ['libelle' => 'Qté comptée', 'format' => 'int', 'largeur' => 12, 'total' => true],
                    ['libelle' => 'Écart', 'format' => 'int', 'largeur' => 10, 'total' => true],
                    ['libelle' => 'Observation', 'largeur' => 30],
                    ['libelle' => 'Compté par', 'largeur' => 26],
                    ['libelle' => 'Date comptage', 'format' => 'datetime', 'largeur' => 17],
                ],
                'lignes'   => $lignes,
                'note'     => $this->noteInventaire($inventaire),
            ]],
            sprintf('Inventaire_%s.xlsx', $inventaire->getNumero()),
            $this->getUser()?->getUserIdentifier()
        );
    }

    private function noteInventaire(Inventaire $inv): ?string
    {
        $notes = [];
        if ($inv->isAnnule()) {
            $notes[] = 'INVENTAIRE ANNULÉ — aucun effet sur le stock.';
        } elseif (!$inv->isValide()) {
            $notes[] = 'PROJET — inventaire non validé, chiffres provisoires.';
        }
        if ($inv->getNbComptees() < $inv->getNbLignes()) {
            $notes[] = sprintf('L\'écart porte sur les %d ligne(s) comptée(s) sur %d.', $inv->getNbComptees(), $inv->getNbLignes());
        }

        return $notes ? implode(' ', $notes) : null;
    }

    /** @return array<string, string> */
    private function metaInventaire(Inventaire $inv): array
    {
        return [
            'N° d\'inventaire' => $inv->getNumero(),
            'Type'             => $inv->getTypeLibelle(),
            'Date de comptage' => $inv->getDateInventaire()->format('d/m/Y'),
            'Statut'           => $inv->isValide()
                ? 'Validé le ' . $inv->getDateValidation()->format('d/m/Y H:i') . ' par ' . ($inv->getValidePar()?->getUserIdentifier() ?? '—')
                : ($inv->isAnnule() ? 'Annulé — aucun effet sur le stock' : 'Projet en cours de comptage'),
            'Ouvert par'       => ($inv->getCreePar()?->getUserIdentifier() ?? '—') . ' le ' . $inv->getCreatedAt()->format('d/m/Y H:i'),
            'Édité par'        => ($this->getUser()?->getUserIdentifier() ?? '—') . ' le ' . (new \DateTime())->format('d/m/Y H:i'),
        ];
    }

    /** @return array{par: string, le: \DateTimeInterface} */
    private function edition(): array
    {
        return ['par' => $this->getUser()?->getUserIdentifier() ?? '—', 'le' => new \DateTime()];
    }
}
