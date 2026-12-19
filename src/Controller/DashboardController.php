<?php

namespace App\Controller;

use App\Entity\Demande;
use App\Entity\BonSortie;
use App\Entity\Article;
use App\Entity\Visite;
use App\Entity\Devis;
use App\Entity\Machine;
use App\Entity\User;
use App\Entity\Service;

use App\Entity\MouvementCaisse;
use App\Repository\MouvementCaisseRepository;
use App\Form\MouvementCaisseType;

use App\Service\StockMovementService;
use App\Service\WorkflowNotifier;
use App\Exception\StockException;
use App\Entity\MouvementStock;

use App\Form\DemandeType;
use App\Form\BonSortieType;
use App\Form\VisiteType;
use App\Service\FiltreVisiteurs;
use App\Form\StockType;
use App\Form\DevisType;
use App\Form\MachineType;
use App\Repository\DevisRepository;
use App\Repository\DemandeRepository;
use App\Repository\BonSortieRepository;
use App\Repository\CategoryRepository;
use App\Repository\ArticleAttributRepository;
use App\Repository\SubCategoryRepository;
use App\Repository\VisiteRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\ExpressionLanguage\Expression;

class DashboardController extends AbstractController
{
    /**
     * Demandes que la comptabilité peut voir et accorder : jamais avant le chef de service.
     * « Validé Coordon » n'est plus attribué (le coordonnateur est seulement informé) ; il reste
     * accepté pour ne pas bloquer les anciennes demandes.
     */
    private const DEMANDE_STATUTS_POUR_COMPTA = ['Validé Chef', 'Validé Coordon'];

    #[Route('/', name: 'app_home')]
    public function home(): Response
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_dashboard');
        }
        return $this->redirectToRoute('app_login');
    }

    #[Route('/dashboard', name: 'app_dashboard')]
    public function index(
        Request $request,
        DemandeRepository $demandeRepository,
        BonSortieRepository $bonSortieRepository,
        SubCategoryRepository $subCategoryRepo,
        CategoryRepository $categoryRepo,
        DevisRepository $devisRepository,
        ArticleAttributRepository $attributRepo,
        EntityManagerInterface $em,
        \App\Repository\HistoriqueReapprovisionnementRepository $histoRepo,
        MouvementCaisseRepository $mouvementRepo,
        \App\Service\StockMovementService $stockService,
        \App\Repository\MouvementStockRepository $mouvementStockRepo,
        \App\Service\StockEtatService $stockEtat,
        WorkflowNotifier $workflowNotifier
    ): Response {
        $currentUser = $this->getUser();
        if (!$currentUser) {
            return $this->redirectToRoute('app_login');
        }

        if ($this->isGranted('ROLE_ADMIN')) {
            return $this->redirectToRoute('app_admin_dashboard');
        }

        $roleLabel = 'Utilisateur';
        if ($this->isGranted('ROLE_STOCK')) {
            $roleLabel = 'Magasinier / Gestionnaire de stock';
        } elseif ($this->isGranted('ROLE_COMPTA')) {
            $roleLabel = 'Comptable';
        } elseif ($this->isGranted('ROLE_GUERITE')) {
            $roleLabel = 'Agent de Guérite';
        } elseif ($this->isGranted('ROLE_ACCUEIL') || $this->isGranted('ROLE_RECEPTION')) {
            $roleLabel = 'Accueil / Réception';
        } elseif ($this->isGranted('ROLE_COORDON')) {
            $roleLabel = 'Coordonnateur';
        } elseif ($this->isGranted('ROLE_DG')) {
            $roleLabel = 'Direction Générale';
        } elseif ($this->isGranted('ROLE_CAISSIER')) {
            $roleLabel = 'Caissier';
        }

        $userLocalisation = method_exists($currentUser, 'getLocalisation') ? $currentUser->getLocalisation() : null;
        $estSiteDistant = in_array(strtolower((string) $userLocalisation), ['sedwe', 'bonagere'], true);

        if ($estSiteDistant && $request->isMethod('POST') && $request->request->has('visite')) {
            $this->addFlash('danger', '🚫 La réservation de visite n\'est pas autorisée depuis votre site distant.');
            return $this->redirectToRoute('app_dashboard');
        }

        $stats = [
            'demandes_attente' => count($demandeRepository->findBy(['statut' => 'En attente'])),
            'bons_a_valider'   => count($bonSortieRepository->findBy(['statut' => 'Créé'])),
            'bons_guerite'     => count($bonSortieRepository->findBy(['statut' => 'Validé Coordon']))
        ];

        $articlesEnAlerte = $em->getRepository(Article::class)->findArticlesEnAlerte();
        $nbAlertesStock = count($articlesEnAlerte);

        $dateDebutFiltre = $request->query->get('date_debut', (new \DateTime('today'))->format('Y-m-d'));
        $dateFinFiltre = $request->query->get('date_fin', (new \DateTime('today'))->format('Y-m-d'));

        $qbDevis = $em->getRepository(Devis::class)->createQueryBuilder('d')
            ->where('d.createdAt BETWEEN :start AND :end')
            ->setParameter('start', new \DateTime($dateDebutFiltre . ' 00:00:00'))
            ->setParameter('end', new \DateTime($dateFinFiltre . ' 23:59:59'))
            ->orderBy('d.id', 'DESC');
        $devisListe = $qbDevis->getQuery()->getResult();

        $totalDevisUSD = 0;
        $totalDevisCDF = 0;
        foreach ($devisListe as $d) {
            if ($d->getStatut() === Devis::STATUT_DECAISSE) {
                if ($d->getDevise() === 'CDF') {
                    $totalDevisCDF += (float) $d->getMontant();
                } else {
                    $totalDevisUSD += (float) $d->getMontant();
                }
            }
        }

        $devisEnRetard    = [];
        $nbDevisEnRetard  = 0;
        $aujourdhuiRetard = new \DateTime('today');

        $devisEnRetardRaw = $em->getRepository(Devis::class)->createQueryBuilder('d')
            ->leftJoin('d.user', 'u')->addSelect('u')
            ->where('d.statut = :decaisse')
            ->andWhere('d.dateLimite IS NOT NULL')
            ->andWhere('d.dateLimite < :aujourdhui')
            ->andWhere('d.description NOT LIKE :termine')
            ->setParameter('decaisse', Devis::STATUT_DECAISSE)
            ->setParameter('aujourdhui', $aujourdhuiRetard)
            ->setParameter('termine', '%[TERMINE:%')
            ->orderBy('d.dateLimite', 'ASC')
            ->getQuery()
            ->getResult();

        foreach ($devisEnRetardRaw as $d) {
            $dateLimit = clone $d->getDateLimite();
            $dateLimit->setTime(0, 0, 0);
            $joursRetard = (int) $aujourdhuiRetard->diff($dateLimit)->days;

            $delaiInitial = null;
            if (preg_match('/\[DELAI:(\d+)\]/', (string) $d->getDescription(), $m)) {
                $delaiInitial = (int) $m[1];
            }

            $devisEnRetard[] = [
                'devis'        => $d,
                'joursRetard'  => $joursRetard,
                'delaiInitial' => $delaiInitial,
            ];
        }
        $nbDevisEnRetard = count($devisEnRetard);

        if ($this->isGranted('ROLE_CAISSIER')) {
            $currentUser = $this->getUser();

            $devisAValider = $devisRepository->enAttente(Devis::STATUT_ATTENTE_CAISSE);

            $devisCaisse = $devisRepository->avecSuivis($devisRepository->createQueryBuilder('d')
                ->where('d.statut = :decaisse')
                ->andWhere('d.decaissePar = :user')
                ->andWhere('d.createdAt BETWEEN :start AND :end')
                ->setParameter('decaisse', Devis::STATUT_DECAISSE)
                ->setParameter('user',     $currentUser)
                ->setParameter('start',    new \DateTime($dateDebutFiltre . ' 00:00:00'))
                ->setParameter('end',      new \DateTime($dateFinFiltre   . ' 23:59:59'))
                ->orderBy('d.id', 'DESC')
                ->getQuery()
                ->getResult());

            $totalDevisUSD = 0;
            $totalDevisCDF = 0;
            foreach ($devisCaisse as $d) {
                if ($d->getStatut() === Devis::STATUT_DECAISSE && $d->getDecaissePar() === $currentUser) {
                    if ($d->getDevise() === 'CDF') {
                        $totalDevisCDF += (float) $d->getMontant();
                    } else {
                        $totalDevisUSD += (float) $d->getMontant();
                    }
                }
            }

            return $this->render('dashboard/caisse/index.html.twig', [
                'devisAValider'   => $devisAValider,
                'devisListe'      => $devisCaisse,
                'totalDevisUSD'   => $totalDevisUSD,
                'totalDevisCDF'   => $totalDevisCDF,
                'date_debut'      => $dateDebutFiltre,
                'date_fin'        => $dateFinFiltre,
                'stats'           => $stats,
                'userRole'        => $roleLabel,
                'estSiteDistant'  => $estSiteDistant,
                'devisEnRetard'   => $devisEnRetard,
                'nbDevisEnRetard' => $nbDevisEnRetard,
            ]);
        }

        $userService = method_exists($currentUser, 'getService') ? $currentUser->getService() : null;
        $userDept    = $userService ? $userService->getNom() : '';

        $demandes = [];
        $bonsSortie = [];
        $visites = [];
        $visitesAccueillies = [];
        $rapportGlobal = [];
        $articles = [];
        $attributs = [];
        $categories = [];
        $subCategories = [];
        $selectedCategory = null;
        $selectedSubCategory = null;
        $formDemandeView = null;
        $formBonView = null;
        $formVisiteView = null;
        $formStockView = null;
        $formVisiteGueriteView = null;

        $chefsService = $em->getRepository(User::class)->findBy(
            ['isChefService' => true],
            ['email' => 'ASC']
        );

        $debutAujourdhui = new \DateTime('today 00:00:00');
        $finAujourdhui   = new \DateTime('today 23:59:59');

        $filtreType      = $request->query->get('filtre_type');
        $filtreDateDebut = $request->query->get('filtre_date_debut');
        $filtreDateFin   = $request->query->get('filtre_date_fin');
        $filtreStatut    = $request->query->get('filtre_statut');

        $rolesAutorisesPourDeleguer = ['ROLE_CAISSIER', 'ROLE_ACCUEIL', 'ROLE_RECEPTION'];
        $peutDeleguer = false;
        foreach ($rolesAutorisesPourDeleguer as $role) {
            if ($this->isGranted($role)) {
                $peutDeleguer = true;
                break;
            }
        }

        // ============================================================
        // 1. FORMULAIRE DE VISITE
        // ============================================================
        if (!$estSiteDistant) {
            if ($this->isGranted('ROLE_GUERITE')) {
                $visiteGuerite = new Visite();
                $formVisiteGuerite = $this->createForm(VisiteType::class, $visiteGuerite, [
                    'with_extra_fields' => true,
                    'with_delegation'   => false,
                ]);
                $formVisiteGuerite->handleRequest($request);
                if ($formVisiteGuerite->isSubmitted() && $formVisiteGuerite->isValid()) {
                    $visiteGuerite->setStatut('A_L_ACCUEIL');
                    $visiteGuerite->setDateArrivee(new \DateTime());
                    $em->persist($visiteGuerite);
                    $em->flush();
                    $this->addFlash('success', '✅ Visiteur enregistré — transmis à l\'accueil.');
                    return $this->redirectToRoute('app_dashboard');
                }
                $formVisiteGueriteView = $formVisiteGuerite->createView();
            } elseif ($this->isGranted('ROLE_ACCUEIL') || $this->isGranted('ROLE_RECEPTION')) {
                $visite = new Visite();
                $formVisite = $this->createForm(VisiteType::class, $visite, [
                    'with_extra_fields' => true,
                    'with_delegation'   => $peutDeleguer,
                ]);
                $formVisite->handleRequest($request);
                if ($formVisite->isSubmitted() && $formVisite->isValid()) {
                    $visite->setStatut('VALIDE');
                    $visite->setDateArrivee(new \DateTime());
                    $em->persist($visite);
                    $em->flush();
                    $this->addFlash('success', '✅ Visiteur enregistré et accueilli.');
                    return $this->redirectToRoute('app_dashboard');
                }
                $formVisiteView = $formVisite->createView();
            } elseif (!$this->isGranted('ROLE_DG') && !$this->isGranted('ROLE_ADMIN')) {
                $visite = new Visite();
                $formVisite = $this->createForm(VisiteType::class, $visite, [
                    'with_extra_fields' => false,
                    'with_delegation'   => $peutDeleguer,
                ]);
                $formVisite->handleRequest($request);
                if ($formVisite->isSubmitted() && $formVisite->isValid()) {
                    $visite->setStatut('RESERVE');
                    $em->persist($visite);
                    $em->flush();
                    $this->addFlash('success', '🗓️ Visite réservée.');
                    return $this->redirectToRoute('app_dashboard');
                }
                $formVisiteView = $formVisite->createView();
            }
        }

        // ============================================================
        // 2. FORMULAIRE STOCK
        // ============================================================
        if ($this->isGranted('ROLE_STOCK')) {
            $article = new Article();
            $formStock = $this->createForm(StockType::class, $article);
            $formStock->handleRequest($request);

            if ($formStock->isSubmitted() && $formStock->isValid()) {
                $nomArticle      = $article->getNom();
                $quantiteAjoutee = $article->getQuantite() ?? 0;

                $attributsSoumis = [];
                foreach ($article->getAttributs() as $attr) {
                    $attr->setArticle($article);
                    $attributsSoumis[] = $attr;
                }

                $criteria = ['nom' => $nomArticle];
                if ($article->getMachine() !== null) {
                    $criteria['machine'] = $article->getMachine();
                }
                if ($article->getSubCategory() !== null) {
                    $criteria['subCategory'] = $article->getSubCategory();
                }

                $articleExistant = null;
                foreach ($em->getRepository(Article::class)->findBy($criteria) as $candidat) {
                    if ($this->articleCorrespond($candidat, $attributsSoumis)) {
                        $articleExistant = $candidat;
                        break;
                    }
                }

                // Transaction : si un mouvement est refusé (inventaire en cours, quantité invalide…),
                // l'article, ses variantes et les mouvements déjà passés sont annulés ensemble.
                $em->beginTransaction();
                try {
                    if ($articleExistant) {
                        if ($article->getSeuilAlerte()) {
                            $articleExistant->setSeuilAlerte($article->getSeuilAlerte());
                        }
                        $em->flush();

                        if (empty($attributsSoumis)) {
                            if ($quantiteAjoutee > 0) {
                                $stockService->record(
                                    $articleExistant,
                                    null,
                                    MouvementStock::TYPE_ENTREE,
                                    MouvementStock::MOTIF_REAPPRO,
                                    $quantiteAjoutee,
                                    $this->getUser(),
                                    'Formulaire stock',
                                    'Réapprovisionnement manuel (article)'
                                );
                            }
                        } else {
                            foreach ($attributsSoumis as $attrSoumis) {
                                $signature    = $this->getAttributSignature($attrSoumis);
                                $quantiteAttr = $attrSoumis->getQuantite() ?? $quantiteAjoutee;

                                if ($quantiteAttr <= 0) {
                                    continue;
                                }

                                $attributCible = null;
                                foreach ($articleExistant->getAttributs() as $attrExistant) {
                                    if ($this->getAttributSignature($attrExistant) === $signature) {
                                        $attributCible = $attrExistant;
                                        break;
                                    }
                                }

                                if (!$attributCible) {
                                    $attributCible = new \App\Entity\ArticleAttribut();
                                    $attributCible->setArticle($articleExistant);
                                    $attributCible->setDimension($attrSoumis->getDimension());
                                    $attributCible->setGrammage($attrSoumis->getGrammage());
                                    $attributCible->setCouleur($attrSoumis->getCouleur());
                                    $attributCible->setLongueur($attrSoumis->getLongueur());
                                    $attributCible->setKilogramme($attrSoumis->getKilogramme());
                                    $attributCible->setQuantite(0);
                                    $em->persist($attributCible);
                                    $em->flush();
                                }

                                $stockService->record(
                                    $articleExistant,
                                    $attributCible,
                                    MouvementStock::TYPE_ENTREE,
                                    MouvementStock::MOTIF_REAPPRO,
                                    $quantiteAttr,
                                    $this->getUser(),
                                    'Formulaire stock',
                                    'Réapprovisionnement manuel (attribut)'
                                );
                            }
                        }

                        $em->flush();
                        $this->addFlash('success', '📥 Réapprovisionnement enregistré pour « ' . $nomArticle . ' ».');
                    } else {
                        $quantitesInitiales = [];

                        if ($article->getAttributs()->isEmpty()) {
                            $attr = new \App\Entity\ArticleAttribut();
                            $attr->setArticle($article);
                            $attr->setCouleur('Standard');
                            $attr->setQuantite(0);
                            $em->persist($attr);
                            $quantitesInitiales[] = [$attr, $quantiteAjoutee];
                        } else {
                            foreach ($article->getAttributs() as $attr) {
                                $qte = $attr->getQuantite() ?? $quantiteAjoutee;
                                $quantitesInitiales[] = [$attr, $qte];
                                $attr->setQuantite(0);
                            }
                        }

                        $article->setQuantite(0);
                        $em->persist($article);
                        $em->flush();

                        foreach ($quantitesInitiales as [$attr, $qte]) {
                            if ($qte > 0) {
                                $stockService->record(
                                    $article,
                                    $attr,
                                    MouvementStock::TYPE_ENTREE,
                                    MouvementStock::MOTIF_SAISIE_INITIALE,
                                    $qte,
                                    $this->getUser(),
                                    'Création article #' . $article->getId(),
                                    'Stock initial à la création'
                                );
                            }
                        }
                        $em->flush();
                        $this->addFlash('success', '📥 Nouvel article « ' . $nomArticle . ' » créé avec stock initial.');
                    }
                    $em->commit();
                } catch (StockException $e) {
                    // Mouvement refusé (variante ambiguë, quantité invalide…) : rien n'est enregistré
                    $em->rollback();
                    $this->addFlash('danger', '❌ ' . $e->getMessage());
                } catch (\Throwable $e) {
                    $em->rollback();
                    throw $e;
                }

                return $this->redirectToRoute('app_dashboard');
            }
            $formStockView = $formStock->createView();
        }

        // ============================================================
        // 3. FORMULAIRE BON DE SORTIE
        // ============================================================
        if ($this->isGranted('ROLE_STOCK') ||
            (!$this->isGranted('ROLE_COORDON') && !$this->isGranted('ROLE_DG') && !$this->isGranted('ROLE_GUERITE') && !$this->isGranted('ROLE_COMPTA') && !$this->isGranted('ROLE_CAISSIER') && !$this->isGranted('ROLE_ADMIN'))) {

            $bonSortie = new BonSortie();
            $formBon = $this->createForm(BonSortieType::class, $bonSortie);
            $formBon->handleRequest($request);

            if ($formBon->isSubmitted() && $formBon->isValid()) {
                $nomSaisi = trim((string) $bonSortie->getNomEmploye());
                if ($nomSaisi === '') {
                    $bonSortie->setNomEmploye($currentUser->getUserIdentifier());
                }

                $deptSaisi = trim((string) $bonSortie->getDepartement());
                if ($deptSaisi === '') {
                    $bonSortie->setDepartement($userDept);
                }

                $bonSortie->setDateCreation(new \DateTime());

                $destination   = $request->request->get('destination');
                $chefServiceId = $request->request->get('chef_service_id');

                if ($destination === 'chef_service' && $chefServiceId) {
                    $chefService = $em->getRepository(User::class)->find((int) $chefServiceId);

                    if ($chefService && method_exists($chefService, 'isChefService') && $chefService->isChefService()) {
                        $bonSortie->setStatut('ATTENTE_CHEF_SERVICE');
                        $bonSortie->setChefDesigne($chefService);
                        if (method_exists($bonSortie, 'setRaison')) {
                            $raison = $bonSortie->getRaison() ?: '';
                            $bonSortie->setRaison(trim($raison . ' | Délégué à : ' . $chefService->getUserIdentifier()));
                        }
                        $this->addFlash('success', '🚀 Bon transmis au chef de service : ' . $chefService->getUserIdentifier());
                    } else {
                        $bonSortie->setStatut('Créé');
                        $this->addFlash('warning', '⚠️ Chef de service introuvable — bon transmis au coordonnateur par défaut.');
                    }
                } elseif ($destination === 'caisse') {
                    $bonSortie->setStatut('ATTENTE_CAISSE');
                    $this->addFlash('success', '🚀 Bon transmis à la Caisse.');
                } else {
                    $bonSortie->setStatut('Créé');
                    $this->addFlash('success', '🚀 Le bon de sortie a été transmis au coordonnateur.');
                }

                $em->persist($bonSortie);
                $em->flush();
                return $this->redirectToRoute('app_dashboard');
            }
            $formBonView = $formBon->createView();
        }

        // ============================================================
        // 4. FORMULAIRE DEMANDE (MEMBRE)
        // ============================================================
        if (!$this->isGranted('ROLE_COORDON') && !$this->isGranted('ROLE_STOCK') && !$this->isGranted('ROLE_DG') && !$this->isGranted('ROLE_GUERITE') && !$this->isGranted('ROLE_COMPTA') && !$this->isGranted('ROLE_CAISSIER') && !$this->isGranted('ROLE_ADMIN')) {
            $demande = new Demande();
            $formDemande = $this->createForm(DemandeType::class, $demande);
            $formDemande->handleRequest($request);

            if ($formDemande->isSubmitted() && $formDemande->isValid()) {
                $nomMaterielSaisi = $formDemande->get('materiel')->getData();
                $attribut = $formDemande->get('attribut')->getData();
                $quantiteDemandee = $demande->getQuantite() ?? 1;

                if (empty($nomMaterielSaisi)) {
                    $this->addFlash('danger', 'Veuillez saisir ou sélectionner un article.');
                    return $this->redirectToRoute('app_dashboard');
                }

                $article = null;
                if ($attribut && method_exists($attribut, 'getArticle')) {
                    $article = $attribut->getArticle();
                }
                if (!$article) {
                    $article = $em->getRepository(Article::class)->findOneBy(['nom' => $nomMaterielSaisi]);
                }

                if ($attribut && method_exists($attribut, 'getQuantite')) {
                    // Le stock de la variante est le seul pertinent (plus de max() avec le total article)
                    $stockDispo = $article ? $stockService->quantiteDisponible($article, $attribut) : (int) ($attribut->getQuantite() ?? 0);

                    if ($stockDispo < $quantiteDemandee) {
                        $this->addFlash('danger', 'Stock insuffisant pour cette variante (' . $stockDispo . ' disponible, ' . $quantiteDemandee . ' demandé).');
                        return $this->redirectToRoute('app_dashboard');
                    }

                    $demande->setMateriel($nomMaterielSaisi . ' (' . $attribut->getValeur() . ')');
                } else {
                    if ($article) {
                        if ($stockService->exigeVariante($article)) {
                            $this->addFlash('danger', sprintf('L\'article « %s » est enregistré avec des attributs (couleur, dimension…) : choisissez la variante demandée.', $article->getNom()));
                            return $this->redirectToRoute('app_dashboard');
                        }
                        if ($stockService->quantiteArticle($article) < $quantiteDemandee) {
                            $this->addFlash('danger', 'Stock insuffisant pour cet article.');
                            return $this->redirectToRoute('app_dashboard');
                        }
                    }
                    $demande->setMateriel($nomMaterielSaisi);
                }
                $demande->setDepartement($userDept);
                $demande->setStatut('En attente');
                // Traçabilité : la demande pointe directement l'article (et la variante via le formulaire)
                $demande->setArticle($article);
                if (method_exists($demande, 'setDemandeur')) {
                    $demande->setDemandeur($currentUser);
                }

                $em->persist($demande);
                $em->flush();

                if ($workflowNotifier->chefsDuService($userDept) === []) {
                    $this->addFlash('warning', WorkflowNotifier::AVERTISSEMENT_SANS_CHEF);
                }

                $this->addFlash('success', sprintf(
                    '✅ Demande #%d enregistrée : %s × %d — statut « En attente »',
                    $demande->getId(),
                    $demande->getMateriel(),
                    $demande->getQuantite() ?? 1
                ));
                return $this->redirectToRoute('app_dashboard', ['_fragment' => 'pane-demandes']);
            }
            $formDemandeView = $formDemande->createView();
        }

        // ============================================================
        // GESTION DES CAS SPÉCIAUX (CHEF DE SERVICE)
        // ============================================================
        if ($currentUser->isChefService() && !$this->isGranted('ROLE_ADMIN')) {
            $serviceChef = $currentUser->getService();
            $userDept = $serviceChef ? $serviceChef->getNom() : '';

            $demandes = $demandeRepository->createQueryBuilder('d')
                ->where('d.departement = :dept')
                ->andWhere('d.statut = :statut')
                ->setParameter('dept', $userDept)
                ->setParameter('statut', 'En attente')
                ->orderBy('d.id', 'DESC')
                ->getQuery()
                ->getResult();

            $bonsSortie = $bonSortieRepository->findBy(['departement' => $userDept], ['id' => 'DESC']);
            $bonsChefService = array_values(array_filter(
                $bonSortieRepository->findBy(['statut' => 'ATTENTE_CHEF_SERVICE'], ['id' => 'DESC']),
                fn (BonSortie $b) => $this->bonConcerneChef($b, $currentUser)
            ));

            $devisAValider = [];
            $devisServiceListe = [];
            $totalDevisUSD = 0;
            $totalDevisCDF = 0;

            if ($serviceChef) {
                $devisAValider = $devisRepository->enAttente(Devis::STATUT_ATTENTE_CHEF, $serviceChef);

                $devisServiceListe = $devisRepository->avecSuivis($devisRepository->createQueryBuilder('dev')
                    ->leftJoin('dev.user', 'u')
                    ->where('u.service = :service OR dev.createdBy IN (
                        SELECT usr.email FROM App\Entity\User usr WHERE usr.service = :service
                    )')
                    ->andWhere('dev.statut <> :attenteChef')
                    ->andWhere('dev.createdAt BETWEEN :start AND :end')
                    ->setParameter('attenteChef', Devis::STATUT_ATTENTE_CHEF)
                    ->setParameter('service', $serviceChef)
                    ->setParameter('start', new \DateTime($dateDebutFiltre . ' 00:00:00'))
                    ->setParameter('end',   new \DateTime($dateFinFiltre   . ' 23:59:59'))
                    ->orderBy('dev.id', 'DESC')
                    ->getQuery()
                    ->getResult());

                foreach ([...$devisAValider, ...$devisServiceListe] as $d) {
                    if ($d->getDevise() === 'CDF') {
                        $totalDevisCDF += (float) $d->getMontant();
                    } else {
                        $totalDevisUSD += (float) $d->getMontant();
                    }
                }
            }

            $rapportGlobal = $demandeRepository->createQueryBuilder('d')
                ->where('d.departement = :dept')
                ->andWhere('d.createdAt BETWEEN :start AND :end')
                ->setParameter('dept', $userDept)
                ->setParameter('start', new \DateTime($dateDebutFiltre . ' 00:00:00'))
                ->setParameter('end', new \DateTime($dateFinFiltre . ' 23:59:59'))
                ->orderBy('d.id', 'DESC')
                ->getQuery()
                ->getResult();

            $articles = $em->getRepository(Article::class)->findAll();

            if (!$formDemandeView) {
                $demande = new Demande();
                $formDemande = $this->createForm(DemandeType::class, $demande);
                $formDemande->handleRequest($request);

                if ($formDemande->isSubmitted() && $formDemande->isValid()) {
                    $nomMaterielSaisi = $formDemande->get('materiel')->getData();
                    $attribut = $formDemande->get('attribut')->getData();
                    $quantiteDemandee = $demande->getQuantite() ?? 1;

                    if (empty($nomMaterielSaisi)) {
                        $this->addFlash('danger', 'Veuillez saisir ou sélectionner un article.');
                        return $this->redirectToRoute('app_dashboard');
                    }

                    $article = null;
                    if ($attribut && method_exists($attribut, 'getArticle')) {
                        $article = $attribut->getArticle();
                    }
                    if (!$article) {
                        $article = $em->getRepository(Article::class)->findOneBy(['nom' => $nomMaterielSaisi]);
                    }

                    if ($attribut && method_exists($attribut, 'getQuantite')) {
                        // Le stock de la variante est le seul pertinent (plus de max() avec le total article)
                        $stockDispo = $article ? $stockService->quantiteDisponible($article, $attribut) : (int) ($attribut->getQuantite() ?? 0);

                        if ($stockDispo < $quantiteDemandee) {
                            $this->addFlash('danger', 'Stock insuffisant pour cette variante (' . $stockDispo . ' disponible, ' . $quantiteDemandee . ' demandé).');
                            return $this->redirectToRoute('app_dashboard');
                        }

                        $demande->setMateriel($nomMaterielSaisi . ' (' . $attribut->getValeur() . ')');
                    } else {
                        if ($article) {
                            if ($stockService->exigeVariante($article)) {
                                $this->addFlash('danger', sprintf('L\'article « %s » est enregistré avec des attributs (couleur, dimension…) : choisissez la variante demandée.', $article->getNom()));
                                return $this->redirectToRoute('app_dashboard');
                            }
                            if ($stockService->quantiteArticle($article) < $quantiteDemandee) {
                                $this->addFlash('danger', 'Stock insuffisant pour cet article.');
                                return $this->redirectToRoute('app_dashboard');
                            }
                        }
                        $demande->setMateriel($nomMaterielSaisi);
                    }

                    $demande->setDepartement($userDept);
                    $demande->setStatut('En attente');
                    // Traçabilité : la demande pointe directement l'article (et la variante via le formulaire)
                    $demande->setArticle($article);
                    if (method_exists($demande, 'setDemandeur')) {
                        $demande->setDemandeur($currentUser);
                    }

                    $em->persist($demande);
                    $em->flush();

                    $this->addFlash('success', sprintf(
                        '✅ Demande #%d enregistrée : %s × %d — statut « En attente »',
                        $demande->getId(),
                        $demande->getMateriel(),
                        $demande->getQuantite() ?? 1
                    ));
                    return $this->redirectToRoute('app_dashboard', ['_fragment' => 'pane-demandes']);
                }
                $formDemandeView = $formDemande->createView();
            }

            return $this->render('dashboard/membre.html.twig', [
                'demandes'        => $demandes,
                'bonsSortie'      => $bonsSortie,
                'rapportGlobal'   => $rapportGlobal,
                'articles'        => $articles,
                'devisAValider'   => $devisAValider,
                'devisListe'      => $devisServiceListe,
                'totalDevisUSD'   => $totalDevisUSD,
                'totalDevisCDF'   => $totalDevisCDF,
                'userRole'        => $roleLabel,
                'stats'           => $stats,
                'formDemande'     => $formDemandeView,
                'formBon'         => $formBonView,
                'formVisite'      => $formVisiteView,
                'date_debut'      => $dateDebutFiltre,
                'date_fin'        => $dateFinFiltre,
                'bonsChefService' => $bonsChefService,
                'isChefService'   => true,
                'estSiteDistant'  => $estSiteDistant,
            ]);
        }

        // ============================================================
        // GUERITE
        // ============================================================
        if ($this->isGranted('ROLE_GUERITE')) {
            $qbBon = $bonSortieRepository->createQueryBuilder('b');
            if ($filtreDateDebut && $filtreDateFin) {
                $qbBon->where('b.dateCreation BETWEEN :debut AND :fin')
                    ->setParameter('debut', new \DateTime($filtreDateDebut . ' 00:00:00'))
                    ->setParameter('fin', new \DateTime($filtreDateFin . ' 23:59:59'));
            } else {
                $qbBon->where('b.dateCreation BETWEEN :debut AND :fin')
                    ->setParameter('debut', $debutAujourdhui)
                    ->setParameter('fin', $finAujourdhui);
            }
            if ($filtreStatut && $filtreStatut !== 'tous') {
                $qbBon->andWhere('b.statut = :statut')->setParameter('statut', $filtreStatut);
            }
            $bonsSortie = $qbBon->orderBy('b.dateCreation', 'DESC')->getQuery()->getResult();

            $qbVisite = $em->getRepository(Visite::class)->createQueryBuilder('v');
            if ($filtreDateDebut && $filtreDateFin) {
                $qbVisite->where('v.dateArrivee BETWEEN :debut AND :fin')
                    ->setParameter('debut', new \DateTime($filtreDateDebut . ' 00:00:00'))
                    ->setParameter('fin', new \DateTime($filtreDateFin . ' 23:59:59'));
            } else {
                $qbVisite->where('v.dateArrivee BETWEEN :debut AND :fin')
                    ->setParameter('debut', $debutAujourdhui)
                    ->setParameter('fin', $finAujourdhui);
            }
            if ($filtreStatut && $filtreStatut !== 'tous') {
                $qbVisite->andWhere('v.statut = :statut')->setParameter('statut', $filtreStatut);
            }
            $visites = $qbVisite->orderBy('v.dateArrivee', 'DESC')->getQuery()->getResult();
            $rdvReserves = $em->getRepository(Visite::class)->findBy(['statut' => 'RESERVE'], ['dateArrivee' => 'DESC']);
            $visitesTerminees = count($em->getRepository(Visite::class)->findBy(['statut' => 'TERMINE']));

            return $this->render('dashboard/guerite.html.twig', [
                'bonsSortie'         => $bonsSortie,
                'visites'            => $visites,
                'rdvReserves'        => $rdvReserves,
                'visitesTerminees'   => $visitesTerminees,
                'societesConnues'    => $em->getRepository(Visite::class)->societesConnues(),
                'userRole'           => $roleLabel,
                'stats'              => $stats,
                'formVisiteGuerite'  => $formVisiteGueriteView,
                'filtre_date_debut'  => $filtreDateDebut,
                'filtre_date_fin'    => $filtreDateFin,
                'filtre_statut'      => $filtreStatut,
                'filtre_type'        => $filtreType,
                'estSiteDistant'     => $estSiteDistant,
            ]);
        }

        // ACCUEIL / RECEPTION
        if ($this->isGranted('ROLE_ACCUEIL') || $this->isGranted('ROLE_RECEPTION')) {
            $visites = $em->getRepository(Visite::class)->findBy(['statut' => 'A_L_ACCUEIL'], ['dateArrivee' => 'DESC']);
            $visitesAccueillies = $em->getRepository(Visite::class)->findBy(['statut' => 'VALIDE'], ['dateArrivee' => 'DESC']);
            $rdvReserves = $em->getRepository(Visite::class)->findBy(['statut' => 'RESERVE'], ['dateArrivee' => 'DESC']);

            $visiteRepo       = $em->getRepository(Visite::class);
            $filtreHistorique = FiltreVisiteurs::depuis($request->query);

            return $this->render('dashboard/accueil.html.twig', [
                'visites'            => $visites,
                'visitesAccueillies' => $visitesAccueillies,
                'chefsService'       => $chefsService,
                'rdvReserves'        => $rdvReserves,
                'filtreHistorique'   => $filtreHistorique,
                'historique'         => $visiteRepo->pageRecus($filtreHistorique, $request->query->getInt('page_visiteurs', 1)),
                'totalHistorique'    => $visiteRepo->compterRecus($filtreHistorique),
                'societesConnues'    => $visiteRepo->societesConnues(),
                'userRole'           => $roleLabel,
                'stats'              => $stats,
                'formVisite'         => $formVisiteView,
                'formBon'            => $formBonView,
                'estSiteDistant'     => $estSiteDistant,
            ]);
        }

        // CHARGEMENT DES DEMANDES SELON LE RÔLE
        if ($this->isGranted('ROLE_STOCK')) {
            $demandes = $demandeRepository->createQueryBuilder('d')
                ->where('d.statut IN (:statuts)')
                ->setParameter('statuts', ['En attente', 'Validé Chef', 'Validé Coordon', 'Validé Compta'])
                ->orderBy('d.id', 'DESC')
                ->getQuery()
                ->getResult();
        } elseif ($this->isGranted('ROLE_COORDON')) {
            $demandes = $demandeRepository->createQueryBuilder('d')
                ->where('d.createdAt BETWEEN :debut AND :fin')
                ->setParameter('debut', $debutAujourdhui)
                ->setParameter('fin',   $finAujourdhui)
                ->orderBy('d.id', 'DESC')
                ->getQuery()
                ->getResult();
        } elseif (!$this->isGranted('ROLE_DG') && !$this->isGranted('ROLE_COMPTA')) {
            $demandes = $demandeRepository->createQueryBuilder('d')
                ->where('d.departement = :dept')
                ->andWhere('d.createdAt BETWEEN :debut AND :fin')
                ->setParameter('dept', $userDept)
                ->setParameter('debut', $debutAujourdhui)
                ->setParameter('fin',   $finAujourdhui)
                ->orderBy('d.id', 'DESC')
                ->getQuery()
                ->getResult();
        }

        if ($this->isGranted('ROLE_GUERITE')) {
            $bonsSortie = $bonSortieRepository->findBy(['statut' => 'Validé Coordon'], ['id' => 'DESC']);
            $visites = $em->getRepository(Visite::class)->findBy(['statut' => 'RESERVE'], ['id' => 'DESC']);
        } elseif ($this->isGranted('ROLE_STOCK') || $this->isGranted('ROLE_COORDON')) {
            $bonsSortie = $bonSortieRepository->findBy(['departement' => $userDept], ['id' => 'DESC']);
        } else {
            $bonsSortie = [];
        }

        // CATÉGORIES / ATTRIBUTS
        if ($this->isGranted('ROLE_STOCK') || $this->isGranted('ROLE_COORDON') ||
            $this->isGranted('ROLE_DG') || $this->isGranted('ROLE_COMPTA')) {

            $categoryId    = $request->query->get('category');
            $subCategoryId = $request->query->get('subCategory');

            $categories = $categoryRepo->findAll();

            if ($categoryId) {
                $selectedCategory = $categoryRepo->find($categoryId);
                $subCategories    = $selectedCategory
                    ? $subCategoryRepo->findBy(['category' => $selectedCategory])
                    : $subCategoryRepo->findAll();
            } else {
                $subCategories = $subCategoryRepo->findAll();
            }

            if ($subCategoryId) {
                $selectedSubCategory = $subCategoryRepo->find($subCategoryId);
            }

            $attributs = $attributRepo->findAllWithDetails($selectedCategory, $selectedSubCategory);

            $siteParam = $request->query->get('localisation');
            $qbGlobal = $demandeRepository->createQueryBuilder('d');

            if ($dateDebutFiltre && $dateFinFiltre) {
                $qbGlobal->where('d.createdAt BETWEEN :dateDebut AND :dateFin')
                    ->setParameter('dateDebut', new \DateTime($dateDebutFiltre . ' 00:00:00'))
                    ->setParameter('dateFin',   new \DateTime($dateFinFiltre   . ' 23:59:59'));
            } else {
                $qbGlobal->where('d.createdAt BETWEEN :debutAujourdhui AND :finAujourdhui')
                    ->setParameter('debutAujourdhui', $debutAujourdhui)
                    ->setParameter('finAujourdhui',   $finAujourdhui);
            }

            if ($siteParam) {
                $qbGlobal->andWhere('d.localisation = :site')->setParameter('site', $siteParam);
            }

            $rapportGlobal = $qbGlobal->orderBy('d.createdAt', 'DESC')->getQuery()->getResult();
        }

        // COORDONNATEUR
        if ($this->isGranted('ROLE_COORDON')) {
            $demandesCoordon = $demandeRepository->findBy(['statut' => 'Validé Chef'], ['id' => 'DESC']);
            $bonsSortie = $bonSortieRepository->findBy(['statut' => 'Créé'], ['id' => 'DESC']);

            $devisAValider = $devisRepository->enAttente(Devis::STATUT_VALIDE_CHEF);

            // Historique : tout ce qui a passé l'étape du coordonnateur.
            $statutsVisiblesParCoordon = [
                Devis::STATUT_ATTENTE_COMPTA,
                Devis::STATUT_ATTENTE_CHEF_COMPTABLE,
                Devis::STATUT_ATTENTE_DIR,
                Devis::STATUT_ATTENTE_DECAISSEMENT,
                Devis::STATUT_ATTENTE_CAISSE,
                Devis::STATUT_DECAISSE,
                Devis::STATUT_REJETE,
            ];

            $devisCoordon = $devisRepository->avecSuivis($em->getRepository(Devis::class)->createQueryBuilder('d')
                ->leftJoin('d.user', 'u')->addSelect('u')
                ->where('d.statut IN (:statuts)')
                ->andWhere('d.createdAt BETWEEN :start AND :end')
                ->setParameter('statuts', $statutsVisiblesParCoordon)
                ->setParameter('start', new \DateTime($dateDebutFiltre . ' 00:00:00'))
                ->setParameter('end',   new \DateTime($dateFinFiltre   . ' 23:59:59'))
                ->orderBy('d.id', 'DESC')
                ->getQuery()->getResult());

            $totalDevisUSD = 0;
            $totalDevisCDF = 0;
            foreach ([...$devisAValider, ...$devisCoordon] as $d) {
                if ($d->getDevise() === 'CDF') {
                    $totalDevisCDF += (float) $d->getMontant();
                } else {
                    $totalDevisUSD += (float) $d->getMontant();
                }
            }

            if (!$formVisiteView && !$estSiteDistant) {
                $visite = new Visite();
                $formVisiteCoordon = $this->createForm(VisiteType::class, $visite, [
                    'with_extra_fields' => true,
                    'with_delegation'   => false,
                ]);
                $formVisiteCoordon->handleRequest($request);
                if ($formVisiteCoordon->isSubmitted() && $formVisiteCoordon->isValid()) {
                    $visite->setStatut('RESERVE');
                    $visite->setDateArrivee(new \DateTime());
                    $em->persist($visite);
                    $em->flush();
                    $this->addFlash('success', '🗓️ Visite réservée avec succès.');
                    return $this->redirectToRoute('app_dashboard');
                }
                $formVisiteView = $formVisiteCoordon->createView();
            }

            return $this->render('dashboard/coordonnateur.html.twig', [
                'demandes'         => $demandesCoordon,
                'bonsSortie'       => $bonsSortie,
                'devisAValider'    => $devisAValider,
                'devisListe'       => $devisCoordon,
                'totalDevisUSD'    => $totalDevisUSD,
                'totalDevisCDF'    => $totalDevisCDF,
                'userRole'         => $roleLabel,
                'stats'            => $stats,
                'date_debut'       => $dateDebutFiltre,
                'date_fin'         => $dateFinFiltre,
                'rapportGlobal'    => $rapportGlobal,
                'formVisite'       => $formVisiteView,
                'articlesEnAlerte' => $articlesEnAlerte,
                'nbAlertesStock'   => $nbAlertesStock,
                'estSiteDistant'   => $estSiteDistant,
                'devisEnRetard'    => $devisEnRetard,
                'nbDevisEnRetard'  => $nbDevisEnRetard,
            ]);
        }

        // ============================================================
        // COMPTABLE
        // ============================================================
        if ($this->isGranted('ROLE_COMPTA')) {
            $currentUser = $this->getUser();

            // ── Formulaire d'entrée de fonds ────────────────────────
            $mouvement = new MouvementCaisse();
            $mouvement->setType(MouvementCaisse::TYPE_ENTREE);
            $mouvement->setEffectuePar($currentUser);

            $formEntree = $this->createForm(MouvementCaisseType::class, $mouvement);
            $formEntree->handleRequest($request);

            if ($formEntree->isSubmitted() && $formEntree->isValid()) {
                $em->persist($mouvement);
                $em->flush();
                $this->addFlash('success', sprintf(
                    '✅ Entrée enregistrée : %s %s — %s',
                    number_format((float) $mouvement->getMontant(), 2, ',', ' '),
                    $mouvement->getDevise(),
                    $mouvement->getProvenance()
                ));
                return $this->redirectToRoute('app_dashboard');
            }

            $soldeUSD   = $mouvementRepo->getSolde(MouvementCaisse::DEVISE_USD);
            $soldeCDF   = $mouvementRepo->getSolde(MouvementCaisse::DEVISE_CDF);
            $mouvements = $mouvementRepo->findAllOrdered();

            // ── Devis ───────────────────────────────────────────────
            $statutsActifs = [
                Devis::STATUT_ATTENTE_COMPTA,
                Devis::STATUT_ATTENTE_CHEF_COMPTABLE,
                Devis::STATUT_ATTENTE_DIR,
                Devis::STATUT_ATTENTE_DECAISSEMENT,
                Devis::STATUT_ATTENTE_CAISSE,
            ];

            $devisActifs = $em->getRepository(Devis::class)->createQueryBuilder('d')
                ->leftJoin('d.user', 'u')->addSelect('u')
                ->where('d.statut IN (:actifs)')
                ->setParameter('actifs', $statutsActifs)
                ->orderBy('d.id', 'DESC')
                ->getQuery()->getResult();

            $devisHistorique = $em->getRepository(Devis::class)->createQueryBuilder('d')
                ->leftJoin('d.user', 'u')->addSelect('u')
                ->where('d.statut IN (:histo)')
                ->andWhere('d.createdAt BETWEEN :start AND :end')
                ->setParameter('histo', [Devis::STATUT_DECAISSE, Devis::STATUT_REJETE])
                ->setParameter('start', new \DateTime($dateDebutFiltre . ' 00:00:00'))
                ->setParameter('end',   new \DateTime($dateFinFiltre   . ' 23:59:59'))
                ->orderBy('d.id', 'DESC')
                ->getQuery()->getResult();

            $devisListe = $devisRepository->avecSuivis(array_merge($devisActifs, $devisHistorique));

            $devisA_Aiguiller      = [];
            $devisPretsADecaisser  = [];
            $devisEnAttenteCaisse  = [];
            $mesDecaissements      = [];

            foreach ($devisActifs as $d) {
                $statut = $d->getStatut();
                if ($statut === Devis::STATUT_ATTENTE_COMPTA)       $devisA_Aiguiller[] = $d;
                if ($statut === Devis::STATUT_ATTENTE_DECAISSEMENT) $devisPretsADecaisser[] = $d;
                if ($statut === Devis::STATUT_ATTENTE_CAISSE)       $devisEnAttenteCaisse[] = $d;
            }
            foreach ($devisHistorique as $d) {
                if ($d->getStatut() === Devis::STATUT_DECAISSE && $d->getDecaissePar() === $currentUser) {
                    $mesDecaissements[] = $d;
                }
            }

            $tousDecaissements = $em->getRepository(Devis::class)->createQueryBuilder('d')
                ->leftJoin('d.user', 'u')->addSelect('u')
                ->leftJoin('d.decaissePar', 'dp')->addSelect('dp')
                ->where('d.statut = :statut')
                ->andWhere('dp.roles LIKE :roleCompta OR dp.roles LIKE :roleChef OR dp.roles LIKE :roleAdjoint')
                ->setParameter('statut', Devis::STATUT_DECAISSE)
                ->setParameter('roleCompta',  '%ROLE_COMPTA%')
                ->setParameter('roleChef',    '%ROLE_CHEF_COMPTA%')
                ->setParameter('roleAdjoint', '%ROLE_ADJOINT_CHEF_COMPTA%')
                ->orderBy('d.dateDecaissement', 'DESC')
                ->getQuery()
                ->getResult();

            $nbDecaissementsTotal      = count($tousDecaissements);
            $totalTousDecaissementsUSD = 0;
            $totalTousDecaissementsCDF = 0;

            foreach ($tousDecaissements as $d) {
                if ($d->getDevise() === 'CDF') {
                    $totalTousDecaissementsCDF += (float) $d->getMontant();
                } else {
                    $totalTousDecaissementsUSD += (float) $d->getMontant();
                }
            }

            $totalDevisUSD = 0;
            $totalDevisCDF = 0;
            foreach ($mesDecaissements as $d) {
                if ($d->getDevise() === 'CDF') {
                    $totalDevisCDF += (float) $d->getMontant();
                } else {
                    $totalDevisUSD += (float) $d->getMontant();
                }
            }

            // ============================================================
            // ✅ FICHE DE STOCK — calcul inline pour garantir la cohérence
            //    avec ArticleAttribut.quantite (État du stock).
            //    Principe :
            //      S.I = stock initial (inventaire d'ouverture) + mouvements jusqu'au début de période
            //      S.F = S.I + entrées − sorties ± ajustements de la période
            //    => la colonne « Journal » signale tout écart avec le stock enregistré
            // ============================================================
            $ficheDebut = $request->query->get('fiche_debut',
                (new \DateTime('first day of last month'))->format('Y-m-d')
            );
            $ficheFin   = $request->query->get('fiche_fin',
                (new \DateTime('today'))->format('Y-m-d')
            );

            $debutFicheDT = new \DateTime($ficheDebut . ' 00:00:00');
            $finFicheDT   = new \DateTime($ficheFin   . ' 23:59:59');

            // Fiche calculée depuis le stock initial (inventaire d'ouverture) : S.I + E − S ± Aj = S.F
            $ficheStock = $stockEtat->ficheStock($attributs, $debutFicheDT, $finFicheDT);

            return $this->render('dashboard/compta.html.twig', [
                'demandes' => $demandeRepository->createQueryBuilder('d')
                    ->where('d.statut IN (:statuts)')
                    ->setParameter('statuts', self::DEMANDE_STATUTS_POUR_COMPTA)
                    ->orderBy('d.id', 'DESC')
                    ->getQuery()->getResult(),
                'rapportGlobal'             => $rapportGlobal,
                'devisListe'                => $devisListe,
                'mesDecaissements'          => $mesDecaissements,
                'tousDecaissements'         => $tousDecaissements,
                'nbDecaissementsTotal'      => $nbDecaissementsTotal,
                'totalTousDecaissementsUSD' => $totalTousDecaissementsUSD,
                'totalTousDecaissementsCDF' => $totalTousDecaissementsCDF,
                'devisA_Aiguiller'          => $devisA_Aiguiller,
                'devisPretsADecaisser'      => $devisPretsADecaisser,
                'devisEnAttenteCaisse'      => $devisEnAttenteCaisse,
                'totalDevisUSD'             => $totalDevisUSD,
                'totalDevisCDF'             => $totalDevisCDF,
                'userRole'                  => $roleLabel,
                'stats'                     => $stats,
                'formVisite'                => $formVisiteView,
                'date_debut'                => $dateDebutFiltre,
                'date_fin'                  => $dateFinFiltre,
                'articles'                  => $articles,
                'categories'                => $categories,
                'subCategories'             => $subCategories,
                'selectedCategory'          => $selectedCategory,
                'selectedSubCategory'       => $selectedSubCategory,
                'attributs'                 => $attributs,
                'articlesEnAlerte'          => $articlesEnAlerte,
                'nbAlertesStock'            => $nbAlertesStock,
                'formEntree'                => $formEntree->createView(),
                'mouvements'                => $mouvements,
                'soldeUSD'                  => $soldeUSD,
                'soldeCDF'                  => $soldeCDF,
                'estSiteDistant'            => $estSiteDistant,
                'devisEnRetard'             => $devisEnRetard,
                'nbDevisEnRetard'           => $nbDevisEnRetard,
                'ficheStock'                => $ficheStock,
                'fiche_debut'               => $ficheDebut,
                'fiche_fin'                 => $ficheFin,
                'ouvertureStock' => $stockEtat->ouverture(),
            ]);
        }

        // ============================================================
        // STOCK
        // ============================================================
        if ($this->isGranted('ROLE_STOCK')) {
            $articles = $em->getRepository(Article::class)->findAll();

            // Fiche de stock (même logique que la comptabilité)
            $ficheDebut = $request->query->get('fiche_debut',
                (new \DateTime('first day of last month'))->format('Y-m-d')
            );
            $ficheFin   = $request->query->get('fiche_fin',
                (new \DateTime('today'))->format('Y-m-d')
            );

            $debutFicheDT = new \DateTime($ficheDebut . ' 00:00:00');
            $finFicheDT   = new \DateTime($ficheFin   . ' 23:59:59');

            // Fiche calculée depuis le stock initial (inventaire d'ouverture) : S.I + E − S ± Aj = S.F
            $ficheStock = $stockEtat->ficheStock($attributs, $debutFicheDT, $finFicheDT);

            return $this->render('dashboard/stock.html.twig', [
                'demandes'            => $demandes,
                'rapportGlobal'       => $rapportGlobal,
                'userRole'            => $roleLabel,
                'stats'               => $stats,
                'formStock'           => $formStockView,
                'articles'            => $articles,
                'attributs'           => $attributs,
                'categories'          => $categories,
                'subCategories'       => $subCategories,
                'selectedCategory'    => $selectedCategory,
                'selectedSubCategory' => $selectedSubCategory,
                'date_debut'          => $dateDebutFiltre,
                'date_fin'            => $dateFinFiltre,
                'estSiteDistant'      => $estSiteDistant,
                'ficheStock'          => $ficheStock,
                'fiche_debut'         => $ficheDebut,
                'fiche_fin'           => $ficheFin,
                'ouvertureStock' => $stockEtat->ouverture(),
            ]);
        }

        // ============================================================
        // DG & PDG
        // ============================================================
        if ($this->isGranted('ROLE_DG')) {
            $mouvementsCaisse = $em->getRepository(MouvementCaisse::class)->createQueryBuilder('m')
                ->leftJoin('m.effectuePar', 'u')->addSelect('u')
                ->where('u.roles LIKE :caissier')
                ->setParameter('caissier', '%ROLE_CAISSIER%')
                ->orderBy('m.dateMouvement', 'DESC')
                ->setMaxResults(50)
                ->getQuery()->getResult();

            $mouvementsCaisseData = [];
            $totalEntreesCaisseUSD = 0;
            $totalSortiesCaisseUSD = 0;
            $totalEntreesCaisseCDF = 0;
            $totalSortiesCaisseCDF = 0;

            foreach ($mouvementsCaisse as $m) {
                $isEntree = $m->getType() === MouvementCaisse::TYPE_ENTREE;
                $montant  = (float) $m->getMontant();

                if ($m->getDevise() === MouvementCaisse::DEVISE_USD) {
                    if ($isEntree) $totalEntreesCaisseUSD += $montant;
                    else           $totalSortiesCaisseUSD += $montant;
                } else {
                    if ($isEntree) $totalEntreesCaisseCDF += $montant;
                    else           $totalSortiesCaisseCDF += $montant;
                }

                $mouvementsCaisseData[] = [
                    'date'        => $m->getDateMouvement(),
                    'isEntree'    => $isEntree,
                    'montant'     => $montant,
                    'devise'      => $m->getDevise(),
                    'provenance'  => $m->getProvenance(),
                    'categorie'   => $m->getCategorie(),
                    'effectuePar' => $m->getEffectuePar() ? $m->getEffectuePar()->getUserIdentifier() : '—',
                ];
            }

            $limiteUneSemaine = (new \DateTime('today'))->modify('-7 days')->setTime(0, 0, 0);
            $finAujourdhuiDG  = new \DateTime('today 23:59:59');

            $devisListeDG = $em->getRepository(Devis::class)->createQueryBuilder('d')
                ->leftJoin('d.user', 'u')->addSelect('u')
                ->where('d.passageDG = :oui')
                ->andWhere('d.createdAt BETWEEN :limite AND :fin')
                ->setParameter('oui', true)
                ->setParameter('limite', $limiteUneSemaine)
                ->setParameter('fin',    $finAujourdhuiDG)
                ->orderBy('d.id', 'DESC')
                ->getQuery()->getResult();

            $totalDevisUSD_DG = 0;
            $totalDevisCDF_DG = 0;
            foreach ($devisListeDG as $d) {
                if ($d->getStatut() === Devis::STATUT_DECAISSE) {
                    if ($d->getDevise() === 'CDF') $totalDevisCDF_DG += (float) $d->getMontant();
                    else                          $totalDevisUSD_DG += (float) $d->getMontant();
                }
            }

            $articlesDG = $em->getRepository(Article::class)->findAll();

            $totalQuantiteStock = 0;
            $articlesParCategorie = [];
            $topArticles = [];

            foreach ($articlesDG as $art) {
                $qte = $art->getQuantite() ?? 0;
                $totalQuantiteStock += $qte;

                $catNom = 'Sans catégorie';
                if (method_exists($art, 'getCategory') && $art->getCategory()) {
                    $catNom = $art->getCategory()->getNom();
                } elseif (method_exists($art, 'getSubCategory') && $art->getSubCategory()) {
                    $catNom = $art->getSubCategory()->getNom();
                }

                if (!isset($articlesParCategorie[$catNom])) {
                    $articlesParCategorie[$catNom] = ['count' => 0, 'quantite' => 0];
                }
                $articlesParCategorie[$catNom]['count']++;
                $articlesParCategorie[$catNom]['quantite'] += $qte;

                $machineNom = '';
                if (method_exists($art, 'getMachine') && $art->getMachine()) {
                    $machineNom = $art->getMachine()->getNom();
                }

                $attributsArticle = [];
                $attrLabels = [];
                foreach ($art->getAttributs() as $attr) {
                    $labelAttr = $attr->getValeur();
                    $attrLabels[] = $labelAttr;

                    $attributsArticle[] = [
                        'label'    => $labelAttr,
                        'quantite' => method_exists($attr, 'getQuantite') ? ($attr->getQuantite() ?? 0) : 0,
                    ];
                }
                $attrStr = implode(', ', $attrLabels);

                $labelUnique = $art->getNom();
                if ($machineNom) $labelUnique .= ' [' . $machineNom . ']';
                if ($attrStr)    $labelUnique .= ' - ' . $attrStr;

                $topArticles[] = [
                    'nom'       => $art->getNom(),
                    'label'     => $labelUnique,
                    'machine'   => $machineNom,
                    'quantite'  => $qte,
                    'seuil'     => $art->getSeuilAlerte() ?? 0,
                    'categorie' => $catNom,
                    'attributs' => $attributsArticle,
                ];
            }

            usort($topArticles, fn($a, $b) => $b['quantite'] <=> $a['quantite']);
            $topArticles = array_slice($topArticles, 0, 10);

            $categoriesLabels = [];
            $categoriesQuantites = [];
            foreach ($articlesParCategorie as $cat => $data) {
                $categoriesLabels[] = $cat;
                $categoriesQuantites[] = $data['quantite'];
            }

            $soldeCaisseUSD = $mouvementRepo->getSolde(MouvementCaisse::DEVISE_USD);
            $soldeCaisseCDF = $mouvementRepo->getSolde(MouvementCaisse::DEVISE_CDF);

            $estVraimentPDG = method_exists($currentUser, 'isPDG') && $currentUser->isPDG() === true;

            $vars = [
                'demandes'             => $demandes,
                'rapportGlobal'        => $rapportGlobal,
                'bonsSortie'           => $bonsSortie,
                'articles'             => $articles,
                'devisListe'           => $devisListeDG,
                'userRole'             => $roleLabel,
                'stats'                => $stats,
                'date_debut'           => $dateDebutFiltre,
                'date_fin'             => $dateFinFiltre,
                'articlesEnAlerte'     => $articlesEnAlerte,
                'nbAlertesStock'       => $nbAlertesStock,
                'soldeCaisseUSD'       => $soldeCaisseUSD,
                'soldeCaisseCDF'       => $soldeCaisseCDF,
                'articlesDG'           => $articlesDG,
                'totalQuantiteStock'   => $totalQuantiteStock,
                'articlesParCategorie' => $articlesParCategorie,
                'topArticles'          => $topArticles,
                'categoriesLabels'     => $categoriesLabels,
                'categoriesQuantites'  => $categoriesQuantites,
                'estSiteDistant'       => $estSiteDistant,
                'soldeUSD'             => $soldeCaisseUSD,
                'soldeCDF'             => $soldeCaisseCDF,
                'totalDevisUSD'        => $totalDevisUSD_DG,
                'totalDevisCDF'        => $totalDevisCDF_DG,
                'mouvementsCaisseData' => $mouvementsCaisseData,
                'totalEntreesCaisseUSD' => $totalEntreesCaisseUSD,
                'totalSortiesCaisseUSD' => $totalSortiesCaisseUSD,
                'totalEntreesCaisseCDF' => $totalEntreesCaisseCDF,
                'totalSortiesCaisseCDF' => $totalSortiesCaisseCDF,
                'devisEnRetard'        => $devisEnRetard,
                'nbDevisEnRetard'      => $nbDevisEnRetard,
                'visiteursDuJour'      => $em->getRepository(Visite::class)->compterRecus(FiltreVisiteurs::aujourdhui()),
            ];

            if ($estVraimentPDG) {
                $debutJourPDG = new \DateTime('today 00:00:00');

                $vars['mesRdv'] = $em->getRepository(Visite::class)->createQueryBuilder('v')
                    ->where('v.avecDG = :oui')
                    ->andWhere('v.dateArrivee >= :debutJour OR v.dateArrivee IS NULL')
                    ->setParameter('oui', true)
                    ->setParameter('debutJour', $debutJourPDG)
                    ->orderBy('v.dateArrivee', 'ASC')
                    ->setMaxResults(50)
                    ->getQuery()->getResult();

                $vars['rdvDelegues'] = $em->getRepository(Visite::class)->createQueryBuilder('v')
                    ->where('v.responsableDelegue IS NOT NULL')
                    ->andWhere('v.dateArrivee >= :debutJour OR v.dateArrivee IS NULL')
                    ->setParameter('debutJour', $debutJourPDG)
                    ->orderBy('v.dateArrivee', 'ASC')
                    ->setMaxResults(50)
                    ->getQuery()->getResult();
            } else {
                $vars['mesRdv']      = [];
                $vars['rdvDelegues'] = [];
            }

            $vars['isPDG'] = $estVraimentPDG;

            return $this->render('dashboard/directeur.html.twig', $vars);
        }

        // PAR DÉFAUT (MEMBRE ORDINAIRE)
        return $this->render('dashboard/membre.html.twig', [
            'demandes'       => $demandes,
            'bonsSortie'     => $bonsSortie,
            'rapportGlobal'  => $rapportGlobal,
            'articles'       => $articles,
            'devisListe'     => $devisRepository->emisPar($currentUser),
            'totalDevisUSD'  => $totalDevisUSD,
            'totalDevisCDF'  => $totalDevisCDF,
            'userRole'       => $roleLabel,
            'stats'          => $stats,
            'formDemande'    => $formDemandeView,
            'formBon'        => $formBonView,
            'formVisite'     => $formVisiteView,
            'date_debut'     => $dateDebutFiltre,
            'date_fin'       => $dateFinFiltre,
            'isChefService'  => false,
            'estSiteDistant' => $estSiteDistant,
        ]);
    }

    // ============================================================
    // MÉTHODES PRIVÉES
    // ============================================================
    private function articleCorrespond(Article $articleExistant, array $attributsSoumis): bool
    {
        $signaturesSoumises = array_map(fn($a) => $this->getAttributSignature($a), $attributsSoumis);
        sort($signaturesSoumises);

        $signaturesExistantes = [];
        foreach ($articleExistant->getAttributs() as $a) {
            $signaturesExistantes[] = $this->getAttributSignature($a);
        }
        sort($signaturesExistantes);

        if (empty($signaturesSoumises)) {
            if (empty($signaturesExistantes)) return true;
            if (count($signaturesExistantes) === 1 && $signaturesExistantes[0] === '||||') return true;
            return false;
        }

        return $signaturesSoumises === $signaturesExistantes;
    }

    private function getAttributSignature(\App\Entity\ArticleAttribut $attr): string
    {
        return implode('|', [
            mb_strtolower(trim((string) ($attr->getDimension()  ?? ''))),
            mb_strtolower(trim((string) ($attr->getGrammage()   ?? ''))),
            mb_strtolower(trim((string) ($attr->getCouleur()    ?? ''))),
            mb_strtolower(trim((string) ($attr->getLongueur()   ?? ''))),
            mb_strtolower(trim((string) ($attr->getKilogramme() ?? ''))),
        ]);
    }

    #[Route('/dashboard/compta/article/reappro/{id}', name: 'app_article_reappro', methods: ['POST'])]
    #[IsGranted('ROLE_COMPTA')]
    public function updateReapprovisionnement(Request $request, Article $article, EntityManagerInterface $em): Response
    {
        $dateReappro = $request->request->get('date_reapprovisionnement');
        $enCours = $request->request->get('reapprovisionnement_en_cours');
        $ancienneDate = $article->getDateReapprovisionnement();
        $ancienStatut = $article->isReapprovisionnementEnCours();

        if (!empty($dateReappro)) {
            $article->setDateReapprovisionnement(new \DateTime($dateReappro));
        } else {
            $article->setDateReapprovisionnement(null);
        }
        $article->setReapprovisionnementEnCours($enCours === '1');

        if ($ancienneDate != $article->getDateReapprovisionnement()) {
            $h = new \App\Entity\HistoriqueReapprovisionnement();
            $h->setArticle($article);
            $h->setTypeAction('DATE_MODIFIEE');
            $h->setAncienneDateReappro($ancienneDate);
            $h->setNouvelleDateReappro($article->getDateReapprovisionnement());
            $h->setDateAction(new \DateTime());
            $h->setEffectuePar($this->getUser());
            $h->setQuantiteAuMoment($article->getQuantite());
            $h->setSeuilAuMoment($article->getSeuilAlerte());
            $h->setCommentaire('Date de réapprovisionnement mise à jour.');
            $em->persist($h);
        }

        if ($ancienStatut !== $article->isReapprovisionnementEnCours()) {
            $h = new \App\Entity\HistoriqueReapprovisionnement();
            $h->setArticle($article);
            $h->setTypeAction($article->isReapprovisionnementEnCours() ? 'REAPPRO_LANCE' : 'REAPPRO_TERMINE');
            $h->setDateAction(new \DateTime());
            $h->setEffectuePar($this->getUser());
            $h->setQuantiteAuMoment($article->getQuantite());
            $h->setSeuilAuMoment($article->getSeuilAlerte());
            $h->setCommentaire($article->isReapprovisionnementEnCours() ? 'Réapprovisionnement lancé.' : 'Réapprovisionnement terminé.');
            $em->persist($h);
        }

        if (!$article->isReapprovisionnementEnCours() && $article->getQuantite() > $article->getSeuilAlerte()) {
            $article->setAlerteDeclenchee(false);
        }

        $em->flush();
        $this->addFlash('success', '✅ Réapprovisionnement mis à jour.');
        return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/dashboard/compta/article/alerte-toggle/{id}', name: 'app_article_alerte_toggle', methods: ['POST'])]
    #[IsGranted('ROLE_COMPTA')]
    public function toggleAlerte(Article $article, EntityManagerInterface $em): Response
    {
        $article->setAlerteDeclenchee(!$article->isAlerteDeclenchee());
        if (!$article->isAlerteDeclenchee()) {
            $article->setDateSignalementAlerte(null);
        }

        // Traçabilité : toute intervention manuelle sur une alerte est historisée
        $h = new \App\Entity\HistoriqueReapprovisionnement();
        $h->setArticle($article);
        $h->setTypeAction($article->isAlerteDeclenchee() ? 'ALERTE_DECLENCHEE_MANUELLE' : 'ALERTE_LEVEE_MANUELLE');
        $h->setDateAction(new \DateTime());
        $h->setEffectuePar($this->getUser());
        $h->setQuantiteAuMoment($article->getQuantite());
        $h->setSeuilAuMoment($article->getSeuilAlerte());
        $h->setCommentaire($article->isAlerteDeclenchee()
            ? 'Alerte déclenchée manuellement par la comptabilité.'
            : 'Alerte levée manuellement par la comptabilité.');
        $em->persist($h);

        $em->flush();
        return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/dashboard/historique-reappro', name: 'app_historique_reappro')]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function historiqueReappro(\App\Repository\HistoriqueReapprovisionnementRepository $repo): Response
    {
        if (!$this->isGranted('ROLE_COMPTA') && !$this->isGranted('ROLE_DG')) {
            throw $this->createAccessDeniedException('Accès réservé au Comptable et à la DG.');
        }

        return $this->render('dashboard/historique_reappro.html.twig', [
            'historique' => $repo->findAllOrdered(),
        ]);
    }

    #[Route('/dashboard/visite/cloturer/{id}', name: 'app_visite_cloturer', methods: ['POST'])]
    public function cloturerVisite(Visite $visite, EntityManagerInterface $em): Response
    {
        if (!$this->isGranted('ROLE_GUERITE') && !$this->isGranted('ROLE_ACCUEIL') && !$this->isGranted('ROLE_RECEPTION')) {
            throw $this->createAccessDeniedException('Accès refusé.');
        }

        $visite->setStatut('TERMINE');
        $em->flush();
        $this->addFlash('success', '🚪 Le départ du visiteur ' . $visite->getNomVisiteur() . ' a bien été signalé.');
        return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/dashboard/visite/accueillir/{id}', name: 'app_visite_accueillir', methods: ['POST'])]
    public function accueillirVisite(Visite $visite, EntityManagerInterface $em): Response
    {
        if (!$this->isGranted('ROLE_ACCUEIL') && !$this->isGranted('ROLE_RECEPTION') && !$this->isGranted('ROLE_GUERITE')) {
            throw $this->createAccessDeniedException('Accès refusé.');
        }

        if (!in_array($visite->getStatut(), ['A_L_ACCUEIL', 'RESERVE'], true)) {
            $this->addFlash('warning', '⚠️ Ce visiteur a déjà été accueilli.');
            return $this->redirectToRoute('app_dashboard');
        }

        // Réservation : la date enregistrée est celle de la réservation, pas celle de l'arrivée.
        $reservation = $visite->getStatut() === 'RESERVE';
        $visite->setStatut('VALIDE');
        if ($reservation || !$visite->getDateArrivee()) {
            $visite->setDateArrivee(new \DateTime());
        }
        $em->flush();

        $this->addFlash('success', '✅ ' . $visite->getNomVisiteur() . ' a bien été accueilli(e).');
        return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/rapport/pdf', name: 'app_rapport_pdf')]
    public function rapportPdf(Request $request, DemandeRepository $demandeRepository): Response
    {
        $dateDebut = $request->query->get('date_debut', (new \DateTime('today'))->format('Y-m-d'));
        $dateFin   = $request->query->get('date_fin',   (new \DateTime('today'))->format('Y-m-d'));

        $rapportGlobal = $demandeRepository->createQueryBuilder('d')
            ->where('d.createdAt BETWEEN :start AND :end')
            ->setParameter('start', new \DateTime($dateDebut . ' 00:00:00'))
            ->setParameter('end',   new \DateTime($dateFin   . ' 23:59:59'))
            ->orderBy('d.createdAt', 'DESC')
            ->getQuery()->getResult();

        $html = $this->renderView('dashboard/rapport_pdf.html.twig', [
            'rapportGlobal' => $rapportGlobal,
            'date_debut'    => $dateDebut,
            'date_fin'      => $dateFin,
        ]);

        $dompdf = new \Dompdf\Dompdf(['isRemoteEnabled' => true, 'defaultFont' => 'Helvetica']);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        return new Response($dompdf->output(), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="rapport_' . $dateDebut . '_' . $dateFin . '.pdf"',
        ]);
    }

    #[Route('/rapport/excel', name: 'app_rapport_excel')]
    public function rapportExcel(Request $request, DemandeRepository $demandeRepository): Response
    {
        $dateDebut = $request->query->get('date_debut', (new \DateTime('today'))->format('Y-m-d'));
        $dateFin   = $request->query->get('date_fin',   (new \DateTime('today'))->format('Y-m-d'));

        $rapportGlobal = $demandeRepository->createQueryBuilder('d')
            ->where('d.createdAt BETWEEN :start AND :end')
            ->setParameter('start', new \DateTime($dateDebut . ' 00:00:00'))
            ->setParameter('end',   new \DateTime($dateFin   . ' 23:59:59'))
            ->orderBy('d.createdAt', 'DESC')
            ->getQuery()->getResult();

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, ['ID', 'Date', 'Département', 'Matériel', 'Quantité', 'Statut', 'Destination'], ';');
        foreach ($rapportGlobal as $d) {
            fputcsv($handle, [
                $d->getId(),
                $d->getCreatedAt() ? $d->getCreatedAt()->format('d/m/Y H:i') : '',
                $d->getDepartement(),
                $d->getMateriel(),
                $d->getQuantite() ?? 1,
                $d->getStatut(),
                $d->getDestination() ?? '—',
            ], ';');
        }
        rewind($handle);
        $csvContent = stream_get_contents($handle);
        fclose($handle);

        return new Response($csvContent, 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="rapport_' . $dateDebut . '_' . $dateFin . '.csv"',
        ]);
    }

    #[Route('/dashboard/compta/devis/aiguiller/{id}', name: 'app_devis_aiguiller', methods: ['POST'])]
    #[IsGranted('ROLE_COMPTA')]
    public function aiguillerDevis(Request $request, Devis $devis, EntityManagerInterface $em, MouvementCaisseRepository $mouvementRepo): Response
    {
        if ($devis->getStatut() !== Devis::STATUT_ATTENTE_COMPTA) {
            $this->addFlash('danger', '❌ Ce devis n\'est pas prêt à être aiguillé.');
            return $this->redirectToRoute('app_dashboard');
        }

        $choix = $request->request->get('choix_procedure');

        switch ($choix) {
            case 'circuit_complet':
                $devis->setStatut(Devis::STATUT_ATTENTE_CHEF_COMPTABLE);
                $this->addFlash('success', '📤 Devis transmis au Chef Comptable.');
                break;
            case 'bon_caisse':
                $devis->setStatut(Devis::STATUT_ATTENTE_CAISSE);
                $this->addFlash('success', '📤 Bon de demande transmis à la Caisse.');
                break;
            case 'decaisser_direct':
                $devise  = $devis->getDevise();
                $montant = (float) $devis->getMontant();

                // Décaissement autorisé sans contrainte de solde (les sources d'entrée ne bloquent plus).

                $mouvement = new MouvementCaisse();
                $mouvement->setType(MouvementCaisse::TYPE_SORTIE);
                $mouvement->setMontant((string) $montant);
                $mouvement->setDevise($devise);
                $mouvement->setProvenance('Décaissement direct compta — devis #' . $devis->getId());
                $mouvement->setCategorie('DEVIS');
                $mouvement->setDevis($devis);
                $mouvement->setEffectuePar($this->getUser());
                $mouvement->setDateMouvement(new \DateTime());
                $em->persist($mouvement);

                $devis->setStatut(Devis::STATUT_DECAISSE);
                $devis->setDecaissePar($this->getUser());
                $devis->setDateDecaissementPar(new \DateTime());
                $devis->setDateDecaissement(new \DateTime());

                $delai = 30;
                if (preg_match('/\[DELAI:(\d+)\]/', (string) $devis->getDescription(), $m)) {
                    $delai = max(1, (int) $m[1]);
                }
                $devis->setDateLimite((new \DateTime())->modify('+' . $delai . ' days'));

                $devis->setPassageDG(false);
                $this->addFlash('success', '✅ Décaissement direct effectué — devis #' . $devis->getId() . '.');
                break;
            case 'rejeter_devis':
                $devis->rejeter((string) $request->request->get('motif_rejet'));
                $em->flush();
                $this->addFlash('warning', sprintf(
                    '❌ Devis #%d rejeté par la comptabilité (montant : %s %s).',
                    $devis->getId(),
                    number_format((float) $devis->getMontant(), 2, ',', ' '),
                    $devis->getDevise()
                ));
                return $this->redirectToRoute('app_dashboard');
            default:
                $this->addFlash('danger', '❌ Choix invalide.');
                return $this->redirectToRoute('app_dashboard');
        }

        $em->flush();
        return $this->redirectToRoute('app_dashboard');
    }

    /**
     * Retrouve l'article et la variante visés par une demande.
     * Priorité aux relations enregistrées sur la demande (traçables), puis,
     * pour les anciennes demandes, au libellé texte « Nom (variante) ».
     *
     * @return array{0: ?Article, 1: ?\App\Entity\ArticleAttribut}
     */
    private function resoudreCibleDemande(Demande $demande, EntityManagerInterface $em): array
    {
        if ($demande->getAttribut() !== null) {
            return [$demande->getAttribut()->getArticle(), $demande->getAttribut()];
        }
        if ($demande->getArticle() !== null) {
            return [$demande->getArticle(), null];
        }

        $materiel = trim((string) $demande->getMateriel());

        if (preg_match('/^(.+?)\s*\((.+)\)\s*$/', $materiel, $m)) {
            $candidats = $em->getRepository(Article::class)->findBy(['nom' => trim($m[1])]);
            foreach ($candidats as $candidat) {
                foreach ($candidat->getAttributs() as $attr) {
                    if ($attr->getValeur() === trim($m[2])) {
                        return [$candidat, $attr];
                    }
                }
            }
            if (count($candidats) === 1) {
                return [$candidats[0], null];
            }
        }

        return [$em->getRepository(Article::class)->findOneBy(['nom' => $materiel]), null];
    }

    /** Stock disponible pour une demande (variante si connue, sinon total réel de l'article). */
    private function stockDisponiblePourDemande(Demande $demande, EntityManagerInterface $em, StockMovementService $stockService): int
    {
        [$article, $attribut] = $this->resoudreCibleDemande($demande, $em);

        if ($article === null) {
            return $attribut !== null ? (int) ($attribut->getQuantite() ?? 0) : 0;
        }

        return $stockService->quantiteDisponible($article, $attribut);
    }

    #[Route('/dashboard/compta/valider/{id}', name: 'app_demande_compta_valider', methods: ['POST'])]
    #[IsGranted('ROLE_COMPTA')]
    public function validerCompta(Demande $demande, EntityManagerInterface $em, StockMovementService $stockService): Response
    {
        if (!in_array($demande->getStatut(), self::DEMANDE_STATUTS_POUR_COMPTA, true)) {
            $this->addFlash('danger', '❌ Cette demande ne peut pas être validée à cette étape (statut actuel : ' . $demande->getStatut() . ').');
            return $this->redirectToRoute('app_dashboard');
        }

        // Une demande sans variante n'est acceptée que pour un article enregistré sans attribut
        // (voir StockMovementService::exigeVariante) : on la bloque ici plutôt que de la laisser
        // coincée en « Validé Compta ».
        [$articleCible, $attributCible] = $this->resoudreCibleDemande($demande, $em);
        if ($articleCible !== null && $attributCible === null && $stockService->exigeVariante($articleCible)) {
            $this->addFlash('danger', sprintf(
                '🛑 Impossible de valider : « %s » est enregistré avec des attributs mais la demande ne précise pas la variante. Le demandeur doit refaire sa demande en choisissant la variante.',
                $articleCible->getNom()
            ));
            return $this->redirectToRoute('app_dashboard');
        }

        $quantiteDemandee = $demande->getQuantite() ?? 1;
        $stockDisponible  = $this->stockDisponiblePourDemande($demande, $em, $stockService);

        if ($stockDisponible < $quantiteDemandee) {
            $this->addFlash('danger', sprintf(
                '🛑 Impossible de valider. Stock insuffisant pour "%s" (disponible : %d, demandé : %d).',
                $demande->getMateriel(),
                $stockDisponible,
                $quantiteDemandee
            ));
            return $this->redirectToRoute('app_dashboard');
        }

        $demande->setStatut('Validé Compta');
        $em->flush();
        $this->addFlash('success', '💰 Demande validée. Elle est transmise au dépôt pour livraison.');
        return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/dashboard/livrer/{id}', name: 'app_demande_livrer', methods: ['POST'])]
    #[IsGranted('ROLE_STOCK')]
    public function livrer(Demande $demande, EntityManagerInterface $em, StockMovementService $stockService): Response
    {
        [$article, $attributCible] = $this->resoudreCibleDemande($demande, $em);
        if (!$article) {
            $this->addFlash('warning', '⚠️ Article introuvable dans le stock.');
            return $this->redirectToRoute('app_dashboard');
        }

        $quantiteDemandee = $demande->getQuantite() ?? 1;

        // Transaction + verrous : la demande et la variante sont verrouillées pendant la livraison,
        // pour qu'une double soumission ou deux livraisons simultanées ne sortent pas deux fois le stock.
        $em->beginTransaction();
        try {
            $em->refresh($demande, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            if ($demande->getStatut() !== 'Validé Compta') {
                $em->rollback();
                $this->addFlash('danger', '❌ Action interdite. La demande doit d\'abord être validée par la comptabilité (ou a déjà été livrée).');
                return $this->redirectToRoute('app_dashboard');
            }

            $stockService->record(
                $article,
                $attributCible,
                MouvementStock::TYPE_SORTIE,
                MouvementStock::MOTIF_DEMANDE,
                $quantiteDemandee,
                $this->getUser(),
                'Demande #' . $demande->getId(),
                sprintf(
                    'Livraison suite à validation Compta — %s, demandeur : %s',
                    $demande->getDepartement() ?? 'département non renseigné',
                    $demande->getDemandeur()?->getUserIdentifier() ?? 'inconnu'
                )
            );

            $demande->setStatut('Livré par le Stock');
            $departementDemandeur = $demande->getDepartement() ?? 'Non renseigné';
            $destinationSaisie    = trim((string) $demande->getDestination());
            $aUneDestination      = $destinationSaisie !== '';
            $estSiteDistant       = strtolower(trim($departementDemandeur)) !== 'direction';

            $doitCreerBon     = false;
            $statutInitialBon = 'Créé';
            if ($aUneDestination) {
                $doitCreerBon = true;
                $statutInitialBon = 'Créé';
            } elseif ($estSiteDistant) {
                $doitCreerBon = true;
                $statutInitialBon = 'Validé Coordon';
            }

            if ($doitCreerBon) {
                $bonSortie = new BonSortie();
                $bonSortie->setNomEmploye($demande->getDemandeur() ? $demande->getDemandeur()->getUserIdentifier() : 'Demandeur inconnu');
                $bonSortie->setDepartement($departementDemandeur);
                $bonSortie->setDateCreation(new \DateTime());
                $bonSortie->setStatut($statutInitialBon);
                $bonSortie->setIsAllerSansRetour(false);

                $description = 'Sortie stock : ' . $demande->getMateriel() . ' (Qté: ' . $quantiteDemandee . ') — Demande #' . $demande->getId();
                if ($aUneDestination) {
                    $description .= ' → Destination : ' . strtoupper($destinationSaisie);
                }
                $bonSortie->setRaison($description);
                $em->persist($bonSortie);
            }

            $em->flush();
            $em->commit();
        } catch (StockException $e) {
            $em->rollback();
            $this->addFlash('danger', '❌ Livraison refusée : ' . $e->getMessage());
            return $this->redirectToRoute('app_dashboard');
        } catch (\Throwable $e) {
            $em->rollback();
            throw $e;
        }

        if ($doitCreerBon && $aUneDestination) {
            $this->addFlash('success', '🚚 Matériel livré. Un bon de sortie a été créé et transmis au Coordonnateur pour validation.');
        } elseif ($doitCreerBon) {
            $this->addFlash('success', '🚚 Matériel livré. Un bon de sortie pré-validé a été transmis à la guérite.');
        } else {
            $this->addFlash('success', '🚚 Matériel livré et déduit du stock (mouvement interne — pas de bon de sortie).');
        }

        return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/dashboard/bon/valider/{id}', name: 'app_bon_valider', methods: ['POST'])]
    #[IsGranted('ROLE_COORDON')]
    public function validerBon(BonSortie $bonSortie, EntityManagerInterface $em): Response
    {
        $bonSortie->setStatut('Validé Coordon');
        $em->flush();
        $this->addFlash('success', '🖋️ Le bon de sortie a été signé et validé par le coordonnateur.');
        return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/dashboard/guerite/sortie/{id}', name: 'app_guerite_sortie_bon', methods: ['POST'])]
    #[IsGranted('ROLE_GUERITE')]
    public function sortieBon(BonSortie $bonSortie, EntityManagerInterface $em): Response
    {
        $statutsPretsPourSortie = ['Validé Coordon', 'Validé Chef Service', 'Validé Caisse', 'Validé Secrétariat', 'Valide Coordon'];
        if (!in_array($bonSortie->getStatut(), $statutsPretsPourSortie, true)) {
            $this->addFlash('danger', '❌ Ce bon n\'est pas prêt pour la sortie (statut actuel : ' . $bonSortie->getStatut() . ').');
            return $this->redirectToRoute('app_dashboard');
        }
        $bonSortie->setStatut('Sortie effective');
        $em->flush();
        $this->addFlash('success', '✅ Sortie du matériel confirmée pour le bon #' . $bonSortie->getId() . '.');
        return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/dashboard/chef-service/traiter/{id}', name: 'app_chef_service_traiter', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function traiterDemandeChefService(Request $request, Demande $demande, EntityManagerInterface $em): Response
    {
        $currentUser = $this->getUser();
        if (!$currentUser->isChefService()) {
            throw $this->createAccessDeniedException('Accès réservé aux chefs de service.');
        }

        $demandeur = $demande->getDemandeur();
        if ($demandeur && $demandeur->getService() !== $currentUser->getService()) {
            $this->addFlash('danger', '🛑 Vous ne pouvez valider que les demandes des membres de votre service.');
            return $this->redirectToRoute('app_dashboard');
        }

        if ($demande->getStatut() !== 'En attente') {
            $this->addFlash('danger', '❌ Cette demande a déjà été traitée (statut actuel : ' . $demande->getStatut() . ').');
            return $this->redirectToRoute('app_dashboard');
        }

        $action = $request->request->get('action');
        if ($action === 'valider') {
            $demande->setStatut('Validé Chef');
            $this->addFlash('success', '✅ Demande validée et transmise à la comptabilité.');
        } elseif ($action === 'rejeter') {
            $demande->setStatut('Rejeté Chef');
            $this->addFlash('warning', '❌ La demande a été rejetée.');
        } else {
            $this->addFlash('danger', '❌ Action non reconnue.');
            return $this->redirectToRoute('app_dashboard');
        }

        $em->flush();
        return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/dashboard/coordonnateur/valider-devis/{id}', name: 'app_coordonnateur_valider_devis', methods: ['POST'])]
    #[IsGranted('ROLE_COORDON')]
    public function validerDevisCoordon(Request $request, Devis $devis, EntityManagerInterface $em): Response
    {
        if ($devis->getStatut() !== Devis::STATUT_VALIDE_CHEF) {
            $this->addFlash('danger', '❌ Ce devis ne peut pas être validé à cette étape.');
            return $this->redirectToRoute('app_dashboard');
        }

        $nouveauMontant = $request->request->get('nouveau_montant');
        if ($nouveauMontant !== null && is_numeric($nouveauMontant) && $nouveauMontant > 0) {
            if ($devis->getMontantInitial() === null) {
                $devis->setMontantInitial((string) $devis->getMontant());
            }
            $devis->setMontant((float) $nouveauMontant);
        }

        $devis->setStatut(Devis::STATUT_ATTENTE_COMPTA);
        $em->flush();
        $this->addFlash('success', '📤 Devis transmis au Comptable pour aiguillage.');
        return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/dashboard/coordonnateur/rejeter-devis/{id}', name: 'app_coordonnateur_rejeter_devis', methods: ['POST'])]
    #[IsGranted('ROLE_COORDON')]
    public function rejeterDevisCoordon(Devis $devis, EntityManagerInterface $em): Response
    {
        if ($devis->getStatut() !== Devis::STATUT_VALIDE_CHEF) {
            $this->addFlash('danger', '❌ Ce devis ne peut pas être rejeté à cette étape.');
            return $this->redirectToRoute('app_dashboard');
        }
        $devis->setStatut(Devis::STATUT_REJETE);
        $em->flush();
        $this->addFlash('warning', '❌ Le devis a été rejeté par le Coordonnateur.');
        return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/api/recherche-article', name: 'api_recherche_article', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function rechercheArticle(Request $request, EntityManagerInterface $em): JsonResponse
    {
        $nom = $request->query->get('nom');
        if (empty($nom)) {
            return new JsonResponse(['error' => 'Nom requis'], 400);
        }

        try {
            $articles = $em->getRepository(Article::class)->createQueryBuilder('a')
                ->leftJoin('a.attributs', 'attr')->addSelect('attr')
                ->leftJoin('a.machine', 'm')->addSelect('m')
                ->where('a.nom LIKE :nom')
                ->setParameter('nom', '%' . $nom . '%')
                ->orderBy('a.id', 'ASC')
                ->setMaxResults(10)
                ->getQuery()->getResult();

            if (empty($articles)) {
                return new JsonResponse(['found' => false]);
            }

            $attributsGlobal = [];
            $nomAffiche = $articles[0]->getNom();

            foreach ($articles as $article) {
                $nomMachine = $article->getMachine() ? $article->getMachine()->getNom() : null;
                $qteArticle = (int) ($article->getQuantite() ?? 0);

                if ($article->getAttributs()->isEmpty()) {
                    $attributsGlobal[] = [
                        'id'       => null,
                        'valeur'   => $article->getNom() . ' (Standard — stock : ' . $qteArticle . ')',
                        'quantite' => $qteArticle,
                        'article'  => $article->getNom(),
                        'machine'  => $nomMachine,
                        'standard' => true,
                    ];
                    continue;
                }

                foreach ($article->getAttributs() as $attr) {
                    $qteAttr  = $attr->getQuantite();
                    $quantite = ($qteAttr !== null) ? (int) $qteAttr : $qteArticle;

                    $attributsGlobal[] = [
                        'id'       => $attr->getId(),
                        'valeur'   => $attr->getValeur() . ' (stock : ' . $quantite . ')',
                        'quantite' => $quantite,
                        'article'  => $article->getNom(),
                        'machine'  => $nomMachine,
                    ];
                }
            }

            return new JsonResponse([
                'found'     => true,
                'nom'       => $nomAffiche,
                'quantite'  => $articles[0]->getQuantite(),
                'attributs' => $attributsGlobal,
            ]);
        } catch (\Exception $e) {
            return new JsonResponse(['error' => 'Erreur serveur', 'message' => $e->getMessage()], 500);
        }
    }

    #[Route('/dashboard/devis/valider-chef/{id}', name: 'app_devis_valider_chef', methods: ['POST'])]
    #[IsGranted(new Expression("is_granted('ROLE_CHEF_COMPTA') or is_granted('ROLE_ADJOINT_CHEF_COMPTA')"))]
    public function validerDevisChef(Request $request, Devis $devis, EntityManagerInterface $em): Response
    {
        if ($devis->getStatut() !== Devis::STATUT_ATTENTE_CHEF_COMPTABLE) {
            $this->addFlash('danger', '❌ Ce devis n\'est pas prêt pour le visa du chef comptable.');
            return $this->redirectToRoute('app_dashboard');
        }

        $nouveauMontant = $request->request->get('nouveau_montant');
        if ($nouveauMontant !== null && is_numeric($nouveauMontant) && $nouveauMontant > 0) {
            if ($devis->getMontantInitial() === null) {
                $devis->setMontantInitial((string) $devis->getMontant());
            }
            $devis->setMontant((float) $nouveauMontant);
        }

        $user        = $this->getUser();
        $identifiant = $user ? $user->getUserIdentifier() : 'Inconnu';
        $roles       = $user ? $user->getRoles() : [];

        $codeRoleVisa = 'CHEF_COMPTA';
        $libelleRole  = 'Chef Comptable';
        if (in_array('ROLE_ADJOINT_CHEF_COMPTA', $roles) && !in_array('ROLE_CHEF_COMPTA', $roles)) {
            $codeRoleVisa = 'ADJOINT_CHEF_COMPTA';
            $libelleRole  = 'Adjoint Chef Comptable';
        }

        $trace = sprintf('[VISA|%s|%s|%s]', date('d/m/Y H:i'), $identifiant, $codeRoleVisa);
        $devis->setDescription(rtrim((string) $devis->getDescription()) . "\n" . $trace);

        $devis->setPassageDG(true);
        $devis->setStatut(Devis::STATUT_ATTENTE_DIR);
        $em->flush();

        $this->addFlash('success', sprintf(
            '📤 Devis #%d visé par %s (%s) et transmis à la Direction Générale.',
            $devis->getId(),
            $identifiant,
            $libelleRole
        ));

        return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/dashboard/devis/valider-dg/{id}', name: 'app_devis_valider_dg', methods: ['POST'])]
    #[IsGranted('ROLE_DG')]
    public function validerDevisDirecteur(Request $request, Devis $devis, EntityManagerInterface $em): Response
    {
        if ($devis->getStatut() !== Devis::STATUT_ATTENTE_DIR) {
            $this->addFlash('danger', '❌ Ce devis n\'est pas en attente d\'arbitrage de la Direction.');
            return $this->redirectToRoute('app_dashboard');
        }

        $nouveauMontant = $request->request->get('nouveau_montant');
        if ($nouveauMontant !== null && is_numeric($nouveauMontant) && $nouveauMontant > 0) {
            if ($devis->getMontantInitial() === null) {
                $devis->setMontantInitial((string) $devis->getMontant());
            }
            $devis->setMontant((float) $nouveauMontant);
        }

        $devis->setStatut(Devis::STATUT_ATTENTE_DECAISSEMENT);
        $em->flush();
        $this->addFlash('success', '✍️ Devis #' . $devis->getId() . ' validé par la Direction — retourné à la Comptabilité pour décaissement.');
        return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/dashboard/devis/rejeter-chef-comptable/{id}', name: 'app_devis_rejeter_chef_comptable', methods: ['POST'])]
    #[IsGranted(new Expression("is_granted('ROLE_CHEF_COMPTA') or is_granted('ROLE_ADJOINT_CHEF_COMPTA')"))]
    public function rejeterDevisChefComptable(Devis $devis, EntityManagerInterface $em): Response
    {
        if ($devis->getStatut() !== Devis::STATUT_ATTENTE_CHEF_COMPTABLE) {
            $this->addFlash('danger', '❌ Ce devis ne peut pas être rejeté à cette étape.');
            return $this->redirectToRoute('app_dashboard');
        }
        $devis->setStatut(Devis::STATUT_REJETE);
        $em->flush();
        $this->addFlash('warning', '❌ Le devis #' . $devis->getId() . ' a été rejeté par le Chef Comptable.');
        return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/dashboard/devis/decaisser-compta/{id}', name: 'app_devis_compta_decaisser', methods: ['POST'])]
    #[IsGranted('ROLE_COMPTA')]
    public function decaisserDevisCompta(
        Devis $devis,
        EntityManagerInterface $em,
        MouvementCaisseRepository $mouvementRepo
    ): Response {
        if (!$this->enregistrerDecaissement($devis, Devis::STATUT_ATTENTE_DECAISSEMENT, 'Décaissement compta', $em)) {
            $this->addFlash('danger', '❌ Ce devis n\'est pas prêt pour le décaissement.');
            return $this->redirectToRoute('app_dashboard');
        }

        // Le créateur est notifié automatiquement (WorkflowNotificationListener).
        $this->addFlash('success', '💰 Décaissement effectué — devis #' . $devis->getId() . '.'
            . ($devis->getUser() ? ' Le créateur a été notifié.' : ''));

        return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/dashboard/devis/decaisser-caisse/{id}', name: 'app_devis_caisse_decaisser', methods: ['POST'])]
    #[IsGranted('ROLE_CAISSIER')]
    public function decaisserDevisCaisse(
        Devis $devis,
        EntityManagerInterface $em,
        MouvementCaisseRepository $mouvementRepo
    ): Response {
        if (!$this->enregistrerDecaissement($devis, Devis::STATUT_ATTENTE_CAISSE, 'Décaissement caisse', $em)) {
            $this->addFlash('danger', '❌ Ce devis n\'est pas prêt pour le décaissement Caisse.');
            return $this->redirectToRoute('app_dashboard');
        }

        // Le créateur est notifié automatiquement (WorkflowNotificationListener).
        $this->addFlash('success', '💰 Décaissement effectué par la Caisse pour le devis #' . $devis->getId() . '.'
            . ($devis->getUser() ? ' Le créateur a été notifié.' : ''));

        return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/dashboard/bon/rejeter/{id}', name: 'app_bon_rejeter', methods: ['POST'])]
    #[IsGranted('ROLE_COORDON')]
    public function rejeterBon(BonSortie $bonSortie, EntityManagerInterface $em): Response
    {
        if ($bonSortie->getStatut() !== 'Créé') {
            $this->addFlash('danger', '❌ Ce bon ne peut pas être rejeté à cette étape (statut actuel : ' . $bonSortie->getStatut() . ').');
            return $this->redirectToRoute('app_dashboard');
        }
        $bonSortie->setStatut('Rejeté Coordon');
        $em->flush();
        $this->addFlash('warning', '❌ Le bon de sortie #' . $bonSortie->getId() . ' a été rejeté par le Coordonnateur.');
        return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/dashboard/devis/rejeter-dg/{id}', name: 'app_devis_rejeter_dg', methods: ['POST'])]
    #[IsGranted('ROLE_DG')]
    public function rejeterDevisDirecteur(Devis $devis, EntityManagerInterface $em): Response
    {
        if ($devis->getStatut() !== Devis::STATUT_ATTENTE_DIR) {
            $this->addFlash('danger', '❌ Ce devis ne peut pas être rejeté à cette étape.');
            return $this->redirectToRoute('app_dashboard');
        }
        $devis->setStatut(Devis::STATUT_REJETE);
        $em->flush();
        $this->addFlash('warning', '❌ Le devis #' . $devis->getId() . ' a été rejeté par la Direction Générale.');
        return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/dashboard/chef-service/valider-devis/{id}', name: 'app_chef_service_valider_devis', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function chefServiceValiderDevis(Request $request, Devis $devis, EntityManagerInterface $em): Response
    {
        $currentUser = $this->getUser();
        if (!$currentUser->isChefService()) {
            throw $this->createAccessDeniedException('Accès réservé aux chefs de service.');
        }

        $createur = $devis->getUser();
        if (!$createur || $createur->getService() !== $currentUser->getService()) {
            $this->addFlash('danger', '🛑 Ce devis ne concerne pas votre service.');
            return $this->redirectToRoute('app_dashboard');
        }

        if (!in_array($devis->getStatut(), [Devis::STATUT_ATTENTE_CHEF])) {
            $this->addFlash('danger', '❌ Ce devis ne peut plus être validé (statut : ' . $devis->getStatut() . ').');
            return $this->redirectToRoute('app_dashboard');
        }

        $nouveauMontant = $request->request->get('nouveau_montant');
        if ($nouveauMontant !== null && is_numeric($nouveauMontant) && $nouveauMontant > 0) {
            if ($devis->getMontantInitial() === null) {
                $devis->setMontantInitial((string) $devis->getMontant());
            }
            $devis->setMontant((float) $nouveauMontant);
        }

        $devis->setStatut(Devis::STATUT_VALIDE_CHEF);
        $em->flush();
        $this->addFlash('success', '✅ Devis validé et transmis au Coordonnateur.');
        return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/dashboard/chef-service/rejeter-devis/{id}', name: 'app_chef_service_rejeter_devis', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function chefServiceRejeterDevis(Request $request, Devis $devis, EntityManagerInterface $em): Response
    {
        $currentUser = $this->getUser();
        if (!$currentUser->isChefService()) {
            throw $this->createAccessDeniedException('Accès réservé aux chefs de service.');
        }

        $createur = $devis->getUser();
        if (!$createur || $createur->getService() !== $currentUser->getService()) {
            $this->addFlash('danger', '🛑 Ce devis ne concerne pas votre service.');
            return $this->redirectToRoute('app_dashboard');
        }

        if ($devis->getStatut() !== Devis::STATUT_ATTENTE_CHEF) {
            $this->addFlash('danger', '❌ Ce devis ne peut plus être rejeté (statut : ' . $devis->getStatut() . ').');
            return $this->redirectToRoute('app_dashboard');
        }

        $motif = trim((string) $request->request->get('motif_rejet'));
        if ($motif === '') {
            $this->addFlash('danger', '❌ Indiquez le motif du rejet.');
            return $this->redirectToRoute('app_dashboard');
        }

        $devis->rejeter($motif);
        $em->flush();
        $this->addFlash('warning', '❌ Devis #' . $devis->getId() . ' rejeté. L\'agent est notifié avec le motif.');
        return $this->redirectToRoute('app_dashboard');
    }

    // ═══════════════════════════════════════════════════════════════
    // INITIALISATION & RÉGULARISATION DU STOCK (écritures d'ouverture / de correction)
    // ═══════════════════════════════════════════════════════════════

    #[Route('/dashboard/stock/initialisation', name: 'app_stock_initialisation', methods: ['GET'])]
    #[IsGranted('ROLE_COMPTA')]
    public function stockInitialisation(EntityManagerInterface $em, StockMovementService $stockService): Response
    {
        // 1) Variantes avec quantité physique > 0 MAIS aucun mouvement au journal → écriture d'ouverture
        $orphanStocks = $this->variantesSansJournal($em);

        $totalUnites = 0;
        foreach ($orphanStocks as $attr) {
            $totalUnites += (int) $attr->getQuantite();
        }

        // 2) Variantes déjà journalisées dont la quantité enregistrée ≠ solde du journal → régularisation
        $soldes = $stockService->soldesJournal();
        $ecarts = [];
        if ($soldes !== []) {
            $attributs = $em->getRepository(\App\Entity\ArticleAttribut::class)->findBy(['id' => array_keys($soldes)]);
            foreach ($attributs as $attr) {
                $physique = (int) ($attr->getQuantite() ?? 0);
                $journal  = $soldes[$attr->getId()];
                if ($physique !== $journal) {
                    $ecarts[] = [
                        'attribut' => $attr,
                        'physique' => $physique,
                        'journal'  => $journal,
                        'ecart'    => $physique - $journal,
                    ];
                }
            }
            usort($ecarts, fn ($a, $b) => strcmp((string) $a['attribut']->getArticle()?->getNom(), (string) $b['attribut']->getArticle()?->getNom()));
        }

        return $this->render('dashboard/stock_initialisation.html.twig', [
            'orphanStocks' => $orphanStocks,
            'totalUnites'  => $totalUnites,
            'ecarts'       => $ecarts,
            'userRole'     => 'Comptable',
        ]);
    }

    // ⚠️ requirements \d+ : sans cela, « /initialisation/batch » était capturé par cette route
    #[Route('/dashboard/stock/initialisation/{id}', name: 'app_stock_initialiser', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_COMPTA')]
    public function stockInitialiser(
        \App\Entity\ArticleAttribut $attribut,
        Request $request,
        EntityManagerInterface $em,
        StockMovementService $stockService
    ): Response {
        // Sécurité : re-vérifier qu'il n'y a aucun mouvement
        $hasMvt = (int) $em->createQueryBuilder()
            ->select('COUNT(m.id)')
            ->from(MouvementStock::class, 'm')
            ->where('m.attribut = :attr')
            ->setParameter('attr', $attribut)
            ->getQuery()
            ->getSingleScalarResult();

        if ($hasMvt > 0) {
            $this->addFlash('warning', '⚠️ Cette variante a déjà un historique : utilisez la régularisation.');
            return $this->redirectToRoute('app_stock_initialisation');
        }

        $dateInit = $this->lireDateInit($request);
        if ($dateInit === null) {
            $this->addFlash('danger', '❌ Date invalide (elle ne peut pas être dans le futur).');
            return $this->redirectToRoute('app_stock_initialisation');
        }
        $motif = trim((string) $request->request->get('motif', '')) ?: 'Stock initial — reprise de données';

        // ouvrir() journalise la quantité DÉJÀ présente sans la modifier (avant = 0, après = qté)
        try {
            $mvt = $stockService->ouvrir(
                $attribut,
                $dateInit,
                $this->getUser(),
                'Initialisation stock — variante #' . $attribut->getId(),
                $motif
            );
        } catch (StockException $e) {
            $this->addFlash('danger', '❌ ' . $e->getMessage());
            return $this->redirectToRoute('app_stock_initialisation');
        }
        if ($mvt === null) {
            $this->addFlash('warning', '⚠️ Quantité nulle : rien à initialiser.');
            return $this->redirectToRoute('app_stock_initialisation');
        }
        $em->flush();

        $this->addFlash('success', sprintf(
            '✅ Stock initial enregistré : %s [%s] — %d unités au %s.',
            $attribut->getArticle()->getNom(),
            $attribut->getValeur(),
            $mvt->getQuantite(),
            $dateInit->format('d/m/Y')
        ));

        return $this->redirectToRoute('app_stock_initialisation');
    }

    #[Route('/dashboard/stock/initialisation/batch', name: 'app_stock_initialiser_batch', methods: ['POST'])]
    #[IsGranted('ROLE_COMPTA')]
    public function stockInitialiserBatch(
        Request $request,
        EntityManagerInterface $em,
        StockMovementService $stockService
    ): Response {
        $dateInit = $this->lireDateInit($request);
        if ($dateInit === null) {
            $this->addFlash('danger', '❌ Date invalide (elle ne peut pas être dans le futur).');
            return $this->redirectToRoute('app_stock_initialisation');
        }
        $motif = trim((string) $request->request->get('motif', '')) ?: 'Stock initial — reprise de données (batch)';

        $count = 0;
        try {
            foreach ($this->variantesSansJournal($em) as $attr) {
                if ($stockService->ouvrir($attr, $dateInit, $this->getUser(), 'Initialisation stock batch', $motif)) {
                    $count++;
                }
            }
        } catch (StockException $e) {
            // Rien n'a été flushé : aucune écriture partielle
            $this->addFlash('danger', '❌ ' . $e->getMessage());
            return $this->redirectToRoute('app_stock_initialisation');
        }
        $em->flush();

        $this->addFlash('success', sprintf(
            '✅ %d variante(s) initialisée(s) au %s.',
            $count,
            $dateInit->format('d/m/Y')
        ));

        return $this->redirectToRoute('app_stock_initialisation');
    }

    /**
     * Écriture de régularisation : aligne le journal sur la quantité enregistrée,
     * avec un motif obligatoire (mouvement AJUSTEMENT / CORRECTION, signé par le comptable).
     */
    #[Route('/dashboard/stock/regulariser/{id}', name: 'app_stock_regulariser', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_COMPTA')]
    public function stockRegulariser(
        \App\Entity\ArticleAttribut $attribut,
        Request $request,
        EntityManagerInterface $em,
        StockMovementService $stockService
    ): Response {
        try {
            $mvt = $stockService->regulariser($attribut, $this->getUser(), (string) $request->request->get('motif', ''));
        } catch (StockException $e) {
            $this->addFlash('danger', '❌ ' . $e->getMessage());
            return $this->redirectToRoute('app_stock_initialisation');
        }

        if ($mvt === null) {
            $this->addFlash('info', 'ℹ️ Aucun écart : le journal est déjà aligné.');
            return $this->redirectToRoute('app_stock_initialisation');
        }
        $em->flush();

        $this->addFlash('success', sprintf(
            '✅ Régularisation enregistrée : %s [%s] — journal %d → %d (écart %+d).',
            $attribut->getArticle()->getNom(),
            $attribut->getValeur(),
            $mvt->getQuantiteAvant(),
            $mvt->getQuantiteApres(),
            $mvt->getQuantiteApres() - $mvt->getQuantiteAvant()
        ));

        return $this->redirectToRoute('app_stock_initialisation');
    }

    /** @return \App\Entity\ArticleAttribut[] variantes avec stock > 0 et aucun mouvement au journal */
    /**
     * Un bon en attente de chef ne concerne que le chef désigné.
     * Bon ancien sans chef désigné : seuls les chefs du service émetteur.
     */
    private function bonConcerneChef(BonSortie $bon, User $chef): bool
    {
        if ($bon->getChefDesigne() !== null) {
            return $bon->getChefDesigne()->getId() === $chef->getId();
        }
        $service = $chef->getService()?->getNom();

        return $service !== null && $service !== ''
            && mb_strtolower(trim($service)) === mb_strtolower(trim((string) $bon->getDepartement()));
    }

    /**
     * Décaisse un devis : une seule sortie d'argent, même en cas de double clic ou de deux décaissements simultanés.
     * Le devis est verrouillé le temps de l'opération et son statut relu sous verrou.
     * Retourne false si le devis n'est pas (ou plus) à l'étape attendue.
     */
    private function enregistrerDecaissement(Devis $devis, string $statutAttendu, string $provenance, EntityManagerInterface $em): bool
    {
        $em->beginTransaction();
        try {
            $em->refresh($devis, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            if ($devis->getStatut() !== $statutAttendu) {
                $em->rollback();
                return false;
            }

            $devise  = $devis->getDevise();
            $montant = (float) $devis->getMontant();

            // Décaissement autorisé sans contrainte de solde (les sources d'entrée ne bloquent plus).

            $mouvement = new MouvementCaisse();
            $mouvement->setType(MouvementCaisse::TYPE_SORTIE);
            $mouvement->setMontant((string) $montant);
            $mouvement->setDevise($devise);
            $mouvement->setProvenance($provenance . ' — devis #' . $devis->getId());
            $mouvement->setCategorie('DEVIS');
            $mouvement->setDevis($devis);
            $mouvement->setEffectuePar($this->getUser());
            $mouvement->setDateMouvement(new \DateTime());
            $em->persist($mouvement);

            $currentUser = $this->getUser();
            $devis->setStatut(Devis::STATUT_DECAISSE);
            $devis->setDecaissePar($currentUser);
            $devis->setDateDecaissementPar(new \DateTime());
            $devis->setDateDecaissement(new \DateTime());

            $delai = 30;
            if (preg_match('/\[DELAI:(\d+)\]/', (string) $devis->getDescription(), $m)) {
                $delai = max(1, (int) $m[1]);
            }
            $devis->setDateLimite((new \DateTime())->modify('+' . $delai . ' days'));

            $em->flush();
            $em->commit();
        } catch (\Throwable $e) {
            $em->rollback();
            throw $e;
        }

        return true;
    }

    private function variantesSansJournal(EntityManagerInterface $em): array
    {
        return $em->createQueryBuilder()
            ->select('attr', 'art')
            ->from(\App\Entity\ArticleAttribut::class, 'attr')
            ->join('attr.article', 'art')
            ->where('attr.quantite > 0')
            ->andWhere('NOT EXISTS (
                SELECT m.id FROM App\Entity\MouvementStock m WHERE m.attribut = attr
            )')
            ->orderBy('art.nom', 'ASC')
            ->addOrderBy('attr.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    private function lireDateInit(Request $request): ?\DateTime
    {
        $date = \DateTime::createFromFormat(
            '!Y-m-d',
            (string) $request->request->get('date_init', (new \DateTime('today'))->format('Y-m-d'))
        );
        // Un stock initial daté dans le futur serait compté dans le solde du journal
        // mais pas dans la fiche de stock à ce jour : on le refuse.
        if (!$date || $date > new \DateTime('today')) {
            return null;
        }
        return $date;
    }

    #[Route('/dashboard/chef-service/bon/valider/{id}', name: 'app_chef_service_bon_valider', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function validerBonChefService(BonSortie $bonSortie, EntityManagerInterface $em): Response
    {
        $currentUser = $this->getUser();
        if (!$currentUser->isChefService()) {
            throw $this->createAccessDeniedException('Accès réservé aux chefs de service.');
        }
        if (!$this->bonConcerneChef($bonSortie, $currentUser)) {
            $this->addFlash('danger', '🛑 Ce bon a été transmis à un autre chef de service.');
            return $this->redirectToRoute('app_dashboard');
        }
        if ($bonSortie->getStatut() !== 'ATTENTE_CHEF_SERVICE') {
            $this->addFlash('danger', '❌ Ce bon n\'est pas en attente de votre validation.');
            return $this->redirectToRoute('app_dashboard');
        }
        $bonSortie->setStatut('Validé Chef Service');
        if (method_exists($bonSortie, 'setRaison')) {
            $raison = $bonSortie->getRaison() ?: '';
            $bonSortie->setRaison(trim($raison . ' | Validé par chef : ' . $currentUser->getUserIdentifier()));
        }
        $em->flush();
        $this->addFlash('success', '✅ Bon #' . $bonSortie->getId() . ' validé — transmis au Coordonnateur.');
        return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/dashboard/chef-service/bon/rejeter/{id}', name: 'app_chef_service_bon_rejeter', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function rejeterBonChefService(Request $request, BonSortie $bonSortie, EntityManagerInterface $em): Response
    {
        $currentUser = $this->getUser();
        if (!$currentUser->isChefService()) {
            throw $this->createAccessDeniedException('Accès réservé aux chefs de service.');
        }
        if (!$this->bonConcerneChef($bonSortie, $currentUser)) {
            $this->addFlash('danger', '🛑 Ce bon a été transmis à un autre chef de service.');
            return $this->redirectToRoute('app_dashboard');
        }
        if ($bonSortie->getStatut() !== 'ATTENTE_CHEF_SERVICE') {
            $this->addFlash('danger', '❌ Ce bon n\'est pas en attente de votre validation.');
            return $this->redirectToRoute('app_dashboard');
        }
        $motif = trim((string) $request->request->get('motif_rejet', ''));
        $bonSortie->setStatut('Rejeté Chef Service');
        if (method_exists($bonSortie, 'setRaison')) {
            $raison = $bonSortie->getRaison() ?: '';
            $log = ' | Rejeté par chef : ' . $currentUser->getUserIdentifier();
            if ($motif !== '') {
                $log .= ' — Motif : ' . $motif;
            }
            $bonSortie->setRaison(trim($raison . $log));
        }
        $em->flush();
        $this->addFlash('warning', '❌ Bon #' . $bonSortie->getId() . ' rejeté.');
        return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/dashboard/devis/marquer-termine/{id}', name: 'app_devis_marquer_termine', methods: ['POST'])]
    #[IsGranted(new Expression("is_granted('ROLE_CHEF_COMPTA') or is_granted('ROLE_ADJOINT_CHEF_COMPTA') or is_granted('ROLE_ADMIN')"))]
    public function marquerDevisTermine(Devis $devis, EntityManagerInterface $em): Response
    {
        if ($devis->getStatut() !== Devis::STATUT_DECAISSE) {
            $this->addFlash('danger', '❌ Seuls les devis décaissés peuvent être marqués comme terminés.');
            return $this->redirectToRoute('app_dashboard');
        }

        if (preg_match('/\[TERMINE:/', (string) $devis->getDescription())) {
            $this->addFlash('info', 'ℹ️ Ce devis est déjà marqué comme terminé.');
            return $this->redirectToRoute('app_dashboard');
        }

        $identifiant = $this->getUser() ? $this->getUser()->getUserIdentifier() : 'Inconnu';
        $trace = sprintf('[TERMINE:%s|%s]', date('d/m/Y H:i'), $identifiant);

        $devis->setDescription(rtrim((string) $devis->getDescription()) . "\n" . $trace);
        $em->flush();

        $this->addFlash('success', sprintf(
            '✅ Devis #%d marqué comme terminé par %s. L\'alerte de retard est désactivée.',
            $devis->getId(),
            $identifiant
        ));

        return $this->redirectToRoute('app_dashboard');
    }
}