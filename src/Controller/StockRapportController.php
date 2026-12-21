<?php

namespace App\Controller;

use App\Entity\ArticleAttribut;
use App\Entity\Category;
use App\Entity\MouvementStock;
use App\Entity\User;
use App\Service\Export\ExcelExporter;
use App\Service\Export\PdfExporter;
use App\Service\StockEtatService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Consultation détaillée des mouvements de stock et rapports annexables (PDF / Excel) :
 * journal, entrées par jour, sorties par jour, fiche de stock (S.I + E − S ± Aj = S.F).
 */
#[Route('/dashboard/stock/mouvements')]
#[IsGranted('ROLE_COMPTA')]
class StockRapportController extends AbstractController
{
    private const SECTIONS = [
        'journal' => 'Journal des mouvements',
        'entrees' => 'Entrées par jour',
        'sorties' => 'Sorties par jour',
        'fiche'   => 'Fiche de stock',
    ];

    /** Au-delà, la page affiche un extrait (les exports restent complets). */
    private const LIMITE_AFFICHAGE = 1000;

    public function __construct(
        private StockEtatService $etat,
        private EntityManagerInterface $em
    ) {}

    #[Route('', name: 'app_stock_mouvements', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $f       = $this->lireFiltres($request);
        $section = array_key_exists((string) $request->query->get('section'), self::SECTIONS)
            ? (string) $request->query->get('section') : 'journal';

        $donnees = $this->collecter($f);

        return $this->render('stock/mouvements.html.twig', $donnees + [
            'f'               => $f,
            'section'         => $section,
            'sections'        => self::SECTIONS,
            'journalAffiche'  => array_slice($donnees['journal'], 0, self::LIMITE_AFFICHAGE),
            'limiteAffichage' => self::LIMITE_AFFICHAGE,
            'categories'      => $this->em->getRepository(Category::class)->findBy([], ['nom' => 'ASC']),
            'utilisateurs'    => $this->utilisateursAyantMouvemente(),
            'types'           => MouvementStock::TYPES_LIBELLES,
            'motifs'          => MouvementStock::MOTIFS_LIBELLES,
            'query'           => $request->query->all(),
        ]);
    }

    /**
     * section = complet | journal | entrees | sorties | fiche
     */
    #[Route('/export/{format}', name: 'app_stock_mouvements_export', methods: ['GET'], requirements: ['format' => 'pdf|excel'])]
    public function export(string $format, Request $request, PdfExporter $pdf, ExcelExporter $excel): Response
    {
        $f       = $this->lireFiltres($request);
        $section = (string) $request->query->get('section', 'complet');
        $sections = $section === 'complet' || !isset(self::SECTIONS[$section]) ? array_keys(self::SECTIONS) : [$section];

        $donnees   = $this->collecter($f);
        $reference = 'RAP-STK-' . (new \DateTime())->format('Ymd-His');
        $titre     = count($sections) > 1 ? 'Rapport de stock' : self::SECTIONS[$sections[0]];
        $periode   = sprintf('du %s au %s', $f['debut']->format('d/m/Y'), $f['fin']->format('d/m/Y'));
        $fichier   = sprintf('%s_%s_%s', str_replace(' ', '_', $titre), $f['debut']->format('Ymd'), $f['fin']->format('Ymd'));
        $auteur    = $this->getUser()?->getUserIdentifier() ?? '—';

        if ($format === 'pdf') {
            return $pdf->reponse(
                'pdf/stock_rapport.html.twig',
                $donnees + [
                    'f'         => $f,
                    'sections'  => $sections,
                    'titre'     => $titre,
                    'periode'   => $periode,
                    'reference' => $reference,
                    'edite'     => ['par' => $auteur, 'le' => new \DateTime()],
                ],
                $fichier . '.pdf',
                sprintf('Dispromalt — %s %s — Réf. %s', $titre, $periode, $reference),
                'landscape',
                !$request->query->getBoolean('apercu')
            );
        }

        return $excel->reponse(
            $titre,
            [
                'Référence'   => $reference,
                'Période'     => $periode,
                'Filtres'     => $f['libelleFiltres'],
                'Stock initial' => $this->etat->dateOuverture()
                    ? 'Inventaire d\'ouverture ' . $this->etat->ouverture()->getNumero() . ' validé le ' . $this->etat->dateOuverture()->format('d/m/Y H:i')
                    : 'Aucun inventaire d\'ouverture validé (calcul depuis le début du journal)',
                'Édité par'   => $auteur . ' le ' . (new \DateTime())->format('d/m/Y H:i'),
            ],
            $this->feuillesExcel($sections, $donnees),
            $fichier . '.xlsx',
            $auteur
        );
    }

    // ─────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function lireFiltres(Request $r): array
    {
        $q = $r->query;
        $debut = \DateTime::createFromFormat('!Y-m-d', (string) $q->get('du')) ?: new \DateTime('first day of this month 00:00:00');
        $fin   = \DateTime::createFromFormat('!Y-m-d', (string) $q->get('au')) ?: new \DateTime('today');
        $fin->setTime(23, 59, 59);
        if ($fin < $debut) {
            [$debut, $fin] = [(clone $fin)->setTime(0, 0), (clone $debut)->setTime(23, 59, 59)];
        }

        $f = [
            'debut'       => $debut,
            'fin'         => $fin,
            'type'        => array_key_exists((string) $q->get('type'), MouvementStock::TYPES_LIBELLES) ? (string) $q->get('type') : null,
            'motif'       => array_key_exists((string) $q->get('motif'), MouvementStock::MOTIFS_LIBELLES) ? (string) $q->get('motif') : null,
            'categorie'   => ctype_digit((string) $q->get('categorie')) ? (int) $q->get('categorie') : null,
            'article'     => trim((string) $q->get('article')) ?: null,
            'utilisateur' => ctype_digit((string) $q->get('utilisateur')) ? (int) $q->get('utilisateur') : null,
        ];

        $libelles = [];
        if ($f['type'])        $libelles[] = 'Opération : ' . MouvementStock::TYPES_LIBELLES[$f['type']];
        if ($f['motif'])       $libelles[] = 'Motif : ' . MouvementStock::MOTIFS_LIBELLES[$f['motif']];
        if ($f['categorie'])   $libelles[] = 'Catégorie : ' . ($this->em->find(Category::class, $f['categorie'])?->getNom() ?? '#' . $f['categorie']);
        if ($f['article'])     $libelles[] = 'Article contient « ' . $f['article'] . ' »';
        if ($f['utilisateur']) $libelles[] = 'Utilisateur : ' . ($this->em->find(User::class, $f['utilisateur'])?->getUserIdentifier() ?? '#' . $f['utilisateur']);
        $f['libelleFiltres'] = $libelles ? implode(' · ', $libelles) : 'Aucun (tous les mouvements)';

        return $f;
    }

    /** @return array<string, mixed> */
    private function collecter(array $f): array
    {
        $journal = $this->etat->journal($f);

        // Les mouvements antérieurs à l'ouverture restent listés (archive) mais n'entrent dans
        // aucun total ni récapitulatif : mêmes chiffres que la fiche de stock.
        $ouverture = $this->etat->dateOuverture();
        $journalCalcul = $ouverture === null ? $journal
            : array_values(array_filter($journal, fn (MouvementStock $m) => $m->getDateMouvement() >= $ouverture));

        // Fiche de stock : mêmes filtres article / catégorie (type, motif, utilisateur n'ont pas de sens ici)
        $qb = $this->em->createQueryBuilder()
            ->select('attr', 'a', 'c')
            ->from(ArticleAttribut::class, 'attr')
            ->join('attr.article', 'a')
            ->leftJoin('a.category', 'c')
            ->orderBy('c.nom', 'ASC')->addOrderBy('a.nom', 'ASC')->addOrderBy('attr.id', 'ASC');
        if ($f['categorie']) {
            $qb->andWhere('c.id = :cat')->setParameter('cat', $f['categorie']);
        }
        if ($f['article']) {
            $qb->andWhere('a.nom LIKE :art')->setParameter('art', '%' . addcslashes($f['article'], '%_') . '%');
        }
        $fiche = $this->etat->ficheStock($qb->getQuery()->getResult(), $f['debut'], $f['fin'], true);

        $totauxFiche = ['stockInitial' => 0, 'entrees' => 0, 'sorties' => 0, 'ajustements' => 0, 'stockFinal' => 0, 'ecarts' => 0];
        foreach ($fiche as $l) {
            foreach (['stockInitial', 'entrees', 'sorties', 'ajustements', 'stockFinal'] as $k) {
                $totauxFiche[$k] += $l[$k];
            }
            $totauxFiche['ecarts'] += $l['ecartJournal'] !== 0 ? 1 : 0;
        }

        return [
            'journal'       => $journal,
            'totaux'        => $this->etat->totaux($journalCalcul),
            'nbArchives'    => count($journal) - count($journalCalcul),
            'journalCalcul' => $journalCalcul,
            'entreesParJour' => $this->etat->parJour($journalCalcul, MouvementStock::TYPE_ENTREE),
            'sortiesParJour' => $this->etat->parJour($journalCalcul, MouvementStock::TYPE_SORTIE),
            'departements'  => $this->etat->departements($journal),
            'fiche'         => $fiche,
            'totauxFiche'   => $totauxFiche,
            'ouverture'     => $this->etat->ouverture(),
            'debutFiche'    => $this->etat->debutEffectif($f['debut']),
        ];
    }

    /** @return array<int, array> */
    private function feuillesExcel(array $sections, array $d): array
    {
        $feuilles  = [];
        $ouverture = $this->etat->dateOuverture();

        if (in_array('journal', $sections, true)) {
            $archives = array_values(array_filter($d['journal'], fn ($m) => !in_array($m, $d['journalCalcul'], true)));
            foreach (['Journal' => $d['journalCalcul'], 'Archives' => $archives] as $nomFeuille => $mouvements) {
            if ($nomFeuille === 'Archives' && $mouvements === []) {
                continue;
            }
            $lignes = [];
            foreach ($mouvements as $m) {
                $t = $m->getType();
                $lignes[] = [
                    $m->getNumeroPiece(), $m->getDateMouvement(),
                    $m->getArticle()->getNom(), $m->getAttribut()?->getValeur() ?? '—',
                    $m->getArticle()->getCategory()?->getNom() ?? '—',
                    $m->getTypeLibelle(), $m->getMotifLibelle(),
                    $t === MouvementStock::TYPE_OUVERTURE ? $m->getQuantite() : null,
                    $t === MouvementStock::TYPE_ENTREE ? $m->getQuantite() : null,
                    $t === MouvementStock::TYPE_SORTIE ? $m->getQuantite() : null,
                    $t === MouvementStock::TYPE_AJUSTEMENT ? $m->getVariation() : null,
                    $m->getQuantiteAvant(), $m->getQuantiteApres(),
                    $m->getReference() ?? '', $d['departements'][$m->getId()] ?? '',
                    $m->getEffectuePar()?->getUserIdentifier() ?? '—',
                    $m->getCommentaire() ?? '',
                ];
            }
            $feuilles[] = [
                'nom' => $nomFeuille,
                'titre' => $nomFeuille === 'Journal' ? 'Journal des mouvements' : 'Archives — mouvements antérieurs à l\'ouverture (hors calcul)',
                'note' => $nomFeuille === 'Archives'
                    ? 'Mouvements antérieurs à l\'inventaire d\'ouverture : conservés pour mémoire, non repris dans les totaux ni dans la fiche de stock.'
                    : null,
                'colonnes' => [
                    ['libelle' => 'N° pièce', 'largeur' => 12],
                    ['libelle' => 'Date', 'format' => 'datetime', 'largeur' => 16],
                    ['libelle' => 'Article', 'largeur' => 24],
                    ['libelle' => 'Variante', 'largeur' => 24],
                    ['libelle' => 'Catégorie', 'largeur' => 16],
                    ['libelle' => 'Opération', 'largeur' => 12],
                    ['libelle' => 'Motif', 'largeur' => 18],
                    ['libelle' => 'Stock initial', 'format' => 'int', 'largeur' => 10, 'total' => true],
                    ['libelle' => 'Entrée', 'format' => 'int', 'largeur' => 9, 'total' => true],
                    ['libelle' => 'Sortie', 'format' => 'int', 'largeur' => 9, 'total' => true],
                    ['libelle' => 'Ajust. (±)', 'format' => 'int', 'largeur' => 9, 'total' => true],
                    ['libelle' => 'Stock avant', 'format' => 'int', 'largeur' => 10],
                    ['libelle' => 'Stock après', 'format' => 'int', 'largeur' => 10],
                    ['libelle' => 'Référence', 'largeur' => 20],
                    ['libelle' => 'Service demandeur', 'largeur' => 18],
                    ['libelle' => 'Effectué par', 'largeur' => 24],
                    ['libelle' => 'Commentaire', 'largeur' => 50],
                ],
                'lignes' => $lignes,
            ];
            }
        }

        foreach (['entrees' => [MouvementStock::TYPE_ENTREE, 'Entrées', 'entreesParJour'], 'sorties' => [MouvementStock::TYPE_SORTIE, 'Sorties', 'sortiesParJour']] as $cle => [$type, $nom, $source]) {
            if (!in_array($cle, $sections, true)) {
                continue;
            }
            $recap = [];
            $detail = [];
            foreach ($d[$source] as $jour) {
                $recap[] = [$jour['date'], $jour['nb'], $jour['articles'], $jour['quantite']];
                foreach ($jour['lignes'] as $m) {
                    $detail[] = [
                        $m->getDateMouvement(), $m->getNumeroPiece(), $m->getArticle()->getNom(),
                        $m->getAttribut()?->getValeur() ?? '—', $m->getQuantite(), $m->getMotifLibelle(),
                        $m->getReference() ?? '', $d['departements'][$m->getId()] ?? '',
                        $m->getEffectuePar()?->getUserIdentifier() ?? '—',
                    ];
                }
            }
            $feuilles[] = [
                'nom' => $nom . ' par jour', 'titre' => $nom . ' par jour (récapitulatif)',
                'colonnes' => [
                    ['libelle' => 'Jour', 'format' => 'date', 'largeur' => 14],
                    ['libelle' => 'Nb mouvements', 'format' => 'int', 'largeur' => 14, 'total' => true],
                    ['libelle' => 'Nb articles', 'format' => 'int', 'largeur' => 12],
                    ['libelle' => 'Quantité ' . strtolower($nom), 'format' => 'int', 'largeur' => 16, 'total' => true],
                ],
                'lignes' => $recap,
            ];
            $feuilles[] = [
                'nom' => $nom . ' détail', 'titre' => $nom . ' — détail',
                'colonnes' => [
                    ['libelle' => 'Date', 'format' => 'datetime', 'largeur' => 16],
                    ['libelle' => 'N° pièce', 'largeur' => 12],
                    ['libelle' => 'Article', 'largeur' => 26],
                    ['libelle' => 'Variante', 'largeur' => 26],
                    ['libelle' => 'Quantité', 'format' => 'int', 'largeur' => 10, 'total' => true],
                    ['libelle' => 'Motif', 'largeur' => 18],
                    ['libelle' => 'Référence', 'largeur' => 20],
                    ['libelle' => 'Service demandeur', 'largeur' => 18],
                    ['libelle' => 'Effectué par', 'largeur' => 24],
                ],
                'lignes' => $detail,
            ];
        }

        if (in_array('fiche', $sections, true)) {
            $lignes = [];
            foreach ($d['fiche'] as $l) {
                $lignes[] = [
                    $l['article']->getCategory()?->getNom() ?? '—', $l['article']->getNom(), $l['attribut']?->getValeur() ?? 'Sans variante précisée',
                    $l['stockInitial'], $l['entrees'], $l['sorties'], $l['ajustements'], $l['stockFinal'],
                    $l['physique'], $l['ecartJournal'],
                ];
            }
            $feuilles[] = [
                'nom' => 'Fiche de stock', 'titre' => 'Fiche de stock',
                'colonnes' => [
                    ['libelle' => 'Catégorie', 'largeur' => 18],
                    ['libelle' => 'Article', 'largeur' => 28],
                    ['libelle' => 'Variante', 'largeur' => 28],
                    ['libelle' => 'Stock initial', 'format' => 'int', 'largeur' => 12, 'total' => true],
                    ['libelle' => 'Entrées', 'format' => 'int', 'largeur' => 10, 'total' => true],
                    ['libelle' => 'Sorties', 'format' => 'int', 'largeur' => 10, 'total' => true],
                    ['libelle' => 'Ajust. (±)', 'format' => 'int', 'largeur' => 10, 'total' => true],
                    ['libelle' => 'Stock final', 'format' => 'int', 'largeur' => 12, 'total' => true],
                    ['libelle' => 'Stock enregistré', 'format' => 'int', 'largeur' => 14, 'total' => true],
                    ['libelle' => 'Écart', 'format' => 'int', 'largeur' => 9, 'total' => true],
                ],
                'lignes' => $lignes,
                'note' => 'Stock final = Stock initial + Entrées − Sorties ± Ajustements. '
                    . 'Écart = stock enregistré − solde du journal (doit être 0 ; sinon à régulariser).'
                    . ($ouverture && $d['debutFiche'] == $ouverture
                        ? ' Période ramenée à la date d\'ouverture du stock (' . $ouverture->format('d/m/Y H:i') . ').' : ''),
            ];
        }

        return $feuilles;
    }

    /** @return User[] */
    private function utilisateursAyantMouvemente(): array
    {
        return $this->em->createQueryBuilder()
            ->select('DISTINCT u')
            ->from(User::class, 'u')
            ->join(MouvementStock::class, 'm', 'WITH', 'm.effectuePar = u')
            ->orderBy('u.email', 'ASC')
            ->getQuery()->getResult();
    }
}
