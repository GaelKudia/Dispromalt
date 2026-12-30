<?php

namespace App\Controller;

use App\Entity\Bat;
use App\Entity\BatImage;
use App\Entity\BatVisuel;
use App\Entity\Service;
use App\Entity\User;
use App\Exception\BatException;
use App\Form\BatType;
use App\Repository\BatRepository;
use App\Repository\ServiceRepository;
use App\Service\Bat\CircuitBat;
use App\Service\Bat\DroitsBat;
use App\Service\Bat\FichiersBat;
use App\Service\WorkflowNotifier;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Fiches de suivi BAT. Les règles du circuit sont dans CircuitBat, les droits dans DroitsBat.
 */
#[Route('/dashboard/bat')]
#[IsGranted('ROLE_USER')]
class BatController extends AbstractController
{
    /** Filtres de la liste : clé => [libellé, statuts]. « a-traiter » dépend de l'utilisateur. */
    private const FILTRES = [
        'en-cours'   => ['En validation', [
            Bat::STATUT_A_TRAITER, Bat::STATUT_EN_COURS, Bat::STATUT_ATTENTE_CHEF,
            Bat::STATUT_ATTENTE_CLIENT, Bat::STATUT_ATTENTE_COORDON, Bat::STATUT_ATTENTE_COMPTA,
        ]],
        'a-imprimer' => ['À imprimer', [Bat::STATUT_ATTENTE_IMPRESSION]],
        'imprimes'   => ['Imprimés, à livrer', [Bat::STATUT_ATTENTE_LIVRAISON]],
        'livres'     => ['Livrés', [Bat::STATUT_LIVRE]],
        'annules'    => ['Annulés', [Bat::STATUT_ANNULE]],
    ];

    public function __construct(
        private readonly DroitsBat $droits,
        private readonly CircuitBat $circuit,
    ) {
    }

    #[Route('', name: 'app_bat_liste', methods: ['GET'])]
    public function liste(Request $request, BatRepository $bats): Response
    {
        $user = $this->utilisateur();
        if (!$this->droits->aAcces($user)) {
            throw $this->createAccessDeniedException();
        }

        $visibles  = $this->droits->statutsVisibles($user);
        $aTraiter  = $this->droits->statutsATraiter($user);
        $atelier   = $this->droits->atelierDe($user);
        $compteurs = $bats->compterParStatut($user, $visibles, $atelier);
        $nombre    = static fn (array $statuts): int => array_sum(array_intersect_key($compteurs, array_flip($statuts)));
        // « À traiter » : le chef d'un atelier (Digital 1) voit tout, mais n'imprime que les fiches de son atelier.
        $limiter   = $visibles === null && $atelier !== null;
        $nbTraiter = $limiter ? array_sum(array_intersect_key($bats->compterParStatut($user, $aTraiter, $atelier), array_flip($aTraiter))) : $nombre($aTraiter);

        $filtres = $aTraiter === [] ? [] : ['a-traiter' => ['À traiter', $aTraiter]];
        $filtres += self::FILTRES;
        $onglets = [];
        foreach ($filtres as $cle => [$libelle, $statuts]) {
            $onglets[$cle] = ['libelle' => $libelle, 'nb' => $cle === 'a-traiter' ? $nbTraiter : $nombre($statuts)];
        }
        $onglets['tous'] = ['libelle' => 'Tous', 'nb' => array_sum($compteurs)];

        $filtre = (string) $request->query->get('filtre', '');
        if (!isset($onglets[$filtre])) {
            $filtre = isset($onglets['a-traiter']) ? 'a-traiter' : 'tous';
        }
        $recherche = trim((string) $request->query->get('q', ''));
        $soudure   = $request->query->get('soudure') === '1';
        $page      = max(1, min(100000, (int) $request->query->get('page', '1')));
        $resultat  = $bats->page($user, $limiter && $filtre === 'a-traiter' ? $aTraiter : $visibles, $filtres[$filtre][1] ?? null, $recherche, $soudure, $page, $atelier);

        return $this->render('bat/liste.html.twig', [
            'bats'       => $resultat,
            'total'      => count($resultat),
            'pages'      => max(1, (int) ceil(count($resultat) / BatRepository::PAR_PAGE)),
            'page'       => $page,
            'onglets'    => $onglets,
            'filtre'     => $filtre,
            'recherche'  => $recherche,
            'soudure'    => $soudure,
            'peut_creer' => $this->droits->peutCreer($user),
        ]);
    }

    #[Route('/nouveau', name: 'app_bat_nouveau', methods: ['GET', 'POST'])]
    public function nouveau(Request $request, WorkflowNotifier $notifier): Response
    {
        $user = $this->utilisateur();
        if (!$this->droits->peutCreer($user)) {
            throw $this->createAccessDeniedException();
        }

        $bat  = new Bat();
        $form = $this->createForm(BatType::class, $bat);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->circuit->creer($bat, $user);
                $this->addFlash('success', sprintf('Fiche %s créée et envoyée à l\'infographie.', $bat->getNumero()));
                if ($notifier->membresBat(Service::BAT_INFOGRAPHIE) === []) {
                    $this->addFlash('warning', 'Aucun compte actif n\'est rattaché à l\'infographie : personne ne peut encore traiter la fiche. Prévenez l\'administrateur.');
                }

                return $this->redirectToRoute('app_bat_fiche', ['id' => $bat->getId()]);
            } catch (BatException $e) {
                $this->addFlash('danger', $e->getMessage());
            }
        }

        return $this->render('bat/formulaire.html.twig', ['form' => $form, 'bat' => null]);
    }

    #[Route('/services', name: 'app_bat_services', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function services(Request $request, ServiceRepository $services, EntityManagerInterface $em): Response
    {
        $tous = $services->findBy([], ['nom' => 'ASC']);
        if ($request->isMethod('POST')) {
            if (!$this->jetonValide($request, 'bat_services')) {
                return $this->redirectToRoute('app_bat_services');
            }
            $choix = $request->request->all('fonction');
            foreach ($tous as $service) {
                $fonction = $choix[$service->getId()] ?? null;
                if (is_string($fonction)) {
                    $service->setFonctionBat(isset(Service::FONCTIONS_BAT[$fonction]) ? $fonction : null);
                }
            }

            // Sous-services, sur un seul niveau : un service principal n'est lui-même rattaché à rien.
            $parSonId = [];
            foreach ($tous as $service) {
                $parSonId[$service->getId()] = $service;
            }
            $parents = [];
            foreach ($request->request->all('parent') as $id => $parent) {
                if (isset($parSonId[$id]) && is_numeric($parent) && isset($parSonId[(int) $parent]) && (int) $parent !== (int) $id) {
                    $parents[(int) $id] = (int) $parent;
                }
            }
            if (array_intersect_key($parents, array_flip($parents)) !== []) {
                $this->addFlash('danger', 'Un service principal ne peut pas être lui-même le sous-service d\'un autre.');

                return $this->redirectToRoute('app_bat_services');
            }
            foreach ($tous as $service) {
                $service->setParent(null);
            }
            foreach ($parents as $id => $parent) {
                $parSonId[$id]->setParent($parSonId[$parent]);
            }
            $em->flush();
            $this->addFlash('success', 'Services du circuit BAT enregistrés.');

            return $this->redirectToRoute('app_bat_services');
        }

        return $this->render('bat/services.html.twig', ['services' => $tous, 'fonctions' => Service::FONCTIONS_BAT]);
    }

    #[Route('/{id}', name: 'app_bat_fiche', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function fiche(Bat $bat): Response
    {
        $user = $this->utilisateur();
        $this->exigerVue($user, $bat);
        $statut  = $bat->getStatut();
        $traiter = $this->droits->peutTraiter($user, $statut, $bat);

        return $this->render('bat/fiche.html.twig', [
            'bat'           => $bat,
            'visuel'        => $bat->getVisuel(),
            'brouillon'     => $statut === Bat::STATUT_EN_COURS && $traiter ? $bat->getBrouillon() : null,
            'peut_traiter'  => $traiter,
            'peut_valider'  => $traiter && CircuitBat::peutEtreValide($statut),
            'peut_renvoyer' => $traiter && CircuitBat::peutEtreRenvoye($statut),
            'peut_modifier' => $this->droits->peutModifier($user, $bat),
            'peut_annuler'  => $this->droits->peutAnnuler($user, $bat),
            // Le chef, à son étape, a déjà « Renvoyer à l'infographie ».
            'peut_reprendre' => !$traiter && $this->droits->peutReprendre($user, $statut),
            'lien_client'    => $traiter && $bat->getVisuel() !== null && $bat->lienClientOuvert($bat->getVisuel())
                ? $this->generateUrl('app_bat_client', ['jeton' => $bat->getVisuel()->getLienJeton()], UrlGeneratorInterface::ABSOLUTE_URL)
                : null,
            'telephone_client' => self::telephone((string) $bat->getContactClient()),
            'ateliers'         => $statut === Bat::STATUT_ATTENTE_COORDON || $this->droits->peutChangerAtelier($user, $bat) ? $this->droits->ateliers() : [],
            'peut_changer_atelier' => $this->droits->peutChangerAtelier($user, $bat),
        ]);
    }

    /** Fiche au format du papier (A4 paysage), à imprimer ou enregistrer en PDF depuis le navigateur. */
    #[Route('/{id}/imprimer', name: 'app_bat_imprimer', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function imprimer(Bat $bat): Response
    {
        $this->exigerVue($this->utilisateur(), $bat);

        return $this->render('bat/imprimer.html.twig', [
            'bat'    => $bat,
            'visuel' => $bat->getVisuel(),
            'visas'  => $bat->getVisas(),
        ]);
    }

    #[Route('/{id}/modifier', name: 'app_bat_modifier', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function modifier(Bat $bat, Request $request, EntityManagerInterface $em): Response
    {
        $user = $this->utilisateur();
        $this->exigerVue($user, $bat);
        if (!$this->droits->peutModifier($user, $bat)) {
            $this->addFlash('danger', 'Cette fiche ne peut plus être modifiée.');

            return $this->redirectToRoute('app_bat_fiche', ['id' => $bat->getId()]);
        }

        $form = $this->createForm(BatType::class, $bat);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $bat->tracer($user, 'Fiche modifiée');
            $em->flush();
            $this->addFlash('success', 'Fiche enregistrée.');

            return $this->redirectToRoute('app_bat_fiche', ['id' => $bat->getId()]);
        }

        return $this->render('bat/formulaire.html.twig', ['form' => $form, 'bat' => $bat]);
    }

    #[Route('/{id}/prendre', name: 'app_bat_prendre', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function prendre(Bat $bat, Request $request): Response
    {
        return $this->agir($bat, $request, 'Fiche prise en charge.', fn (User $u) => $this->circuit->prendre($bat, $u));
    }

    #[Route('/{id}/visuel', name: 'app_bat_visuel', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function deposerVisuel(Bat $bat, Request $request): Response
    {
        return $this->agir($bat, $request, 'Version envoyée.', fn (User $u) => $this->circuit->deposerVisuel(
            $bat, $u, (string) $request->request->get('travail')
        ));
    }

    #[Route('/{id}/image', name: 'app_bat_image_ajouter', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function ajouterImage(Bat $bat, Request $request): Response
    {
        return $this->agir($bat, $request, 'Visuel ajouté.', fn (User $u) => $this->circuit->ajouterImage(
            $bat, $u, $request->files->get('image'), $this->textesImage($request)
        ), 'preparation');
    }

    #[Route('/{id}/image/{image}/{action}', name: 'app_bat_image', methods: ['POST'], requirements: ['id' => '\d+', 'image' => '\d+', 'action' => 'decrire|retirer|monter'])]
    public function modifierImage(Bat $bat, int $image, string $action, Request $request): Response
    {
        return $this->agir($bat, $request, match ($action) {
            'decrire' => 'Visuel enregistré.',
            'retirer' => 'Visuel retiré.',
            default   => 'Ordre des visuels changé.',
        }, fn (User $u) => match ($action) {
            'decrire' => $this->circuit->decrireImage($bat, $u, $image, $this->textesImage($request)),
            'retirer' => $this->circuit->retirerImage($bat, $u, $image),
            default   => $this->circuit->monterImage($bat, $u, $image),
        }, 'preparation');
    }

    #[Route('/{id}/couleur', name: 'app_bat_couleur_ajouter', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function ajouterCouleur(Bat $bat, Request $request): Response
    {
        $r = $request->request;

        return $this->agir($bat, $request, 'Couleur ajoutée.', fn (User $u) => $this->circuit->ajouterCouleur(
            $bat, $u, (string) $r->get('hex'), (string) $r->get('pantone'),
            [(string) $r->get('cyan'), (string) $r->get('magenta'), (string) $r->get('jaune'), (string) $r->get('noir')]
        ), 'preparation');
    }

    #[Route('/{id}/couleur/{couleur}/retirer', name: 'app_bat_couleur_retirer', methods: ['POST'], requirements: ['id' => '\d+', 'couleur' => '\d+'])]
    public function retirerCouleur(Bat $bat, int $couleur, Request $request): Response
    {
        return $this->agir($bat, $request, 'Couleur retirée.', fn (User $u) => $this->circuit->retirerCouleur($bat, $u, $couleur), 'preparation');
    }

    #[Route('/{id}/accord-client', name: 'app_bat_accord', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function accordClient(Bat $bat, Request $request): Response
    {
        return $this->agir($bat, $request, 'Accord du client enregistré. La fiche part au coordonnateur.', fn (User $u) => $this->circuit->accorderClient(
            $bat, $u,
            (int) $request->request->get('version'),
            (string) $request->request->get('nom_client'),
            (string) $request->request->get('signature'),
            $request->files->get('papier')
        ));
    }

    #[Route('/{id}/valider', name: 'app_bat_valider', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function valider(Bat $bat, Request $request): Response
    {
        $atelier = $request->request->get('atelier');

        return $this->agir($bat, $request, 'Étape validée.', fn (User $u) => $this->circuit->valider(
            $bat, $u, (string) $request->request->get('etape'), is_numeric($atelier) ? (int) $atelier : null
        ));
    }

    #[Route('/{id}/atelier', name: 'app_bat_atelier', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function changerAtelier(Bat $bat, Request $request, WorkflowNotifier $notifier): Response
    {
        return $this->agir($bat, $request, 'Atelier d\'impression changé.', function (User $u) use ($bat, $request, $notifier): void {
            if ($this->circuit->changerAtelier($bat, $u, (int) $request->request->get('atelier'))) {
                $notifier->batAtelierChange($bat, $u);
            }
        });
    }

    #[Route('/{id}/renvoyer', name: 'app_bat_renvoyer', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function renvoyer(Bat $bat, Request $request): Response
    {
        return $this->agir($bat, $request, 'Fiche renvoyée à l\'infographie.', fn (User $u) => $this->circuit->renvoyer(
            $bat, $u, (string) $request->request->get('etape'), (string) $request->request->get('motif')
        ));
    }

    #[Route('/{id}/reprendre', name: 'app_bat_reprendre', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function reprendre(Bat $bat, Request $request): Response
    {
        return $this->agir($bat, $request, 'Fiche reprise : modifiez la version, puis envoyez-la de nouveau.', fn (User $u) => $this->circuit->reprendre(
            $bat, $u, (string) $request->request->get('etape'), (string) $request->request->get('motif')
        ), 'preparation');
    }

    #[Route('/{id}/lien-client', name: 'app_bat_lien_client', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function lienClient(Bat $bat, Request $request): Response
    {
        return $this->agir($bat, $request, 'Lien créé : envoyez-le au client.', fn (User $u) => $this->circuit->creerLienClient($bat, $u), 'envoi-client');
    }

    /**
     * Numéro trouvé dans le contact du client, au format international attendu par WhatsApp.
     * Un numéro local (0…) est compris comme congolais (+243).
     */
    private static function telephone(string $contact): string
    {
        if (preg_match('/\+?\d[\d .\-]{7,}\d/', $contact, $m) !== 1) {
            return '';
        }
        $chiffres = preg_replace('/\D/', '', $m[0]);

        return match (true) {
            str_starts_with($m[0], '+')  => $chiffres,
            str_starts_with($chiffres, '00') => substr($chiffres, 2),
            str_starts_with($chiffres, '0')  => '243' . substr($chiffres, 1),
            default                      => $chiffres,
        };
    }

    #[Route('/{id}/signaler', name: 'app_bat_signaler', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function signaler(Bat $bat, Request $request, WorkflowNotifier $notifier): Response
    {
        return $this->agir($bat, $request, 'Le commercial est prévenu. La fiche reste à la comptabilité.', function (User $u) use ($bat, $request, $notifier): void {
            $motif = (string) $request->request->get('motif');
            $this->circuit->signaler($bat, $u, $motif);
            $notifier->batSignale($bat, trim($motif), $u);
        });
    }

    #[Route('/{id}/annuler', name: 'app_bat_annuler', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function annuler(Bat $bat, Request $request): Response
    {
        return $this->agir($bat, $request, 'Fiche annulée.', fn (User $u) => $this->circuit->annuler($bat, $u, (string) $request->request->get('motif')));
    }

    #[Route('/fichier/{id}/accord', name: 'app_bat_fichier', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function fichierAccord(BatVisuel $visuel, FichiersBat $fichiers): Response
    {
        $this->exigerVue($this->utilisateur(), $visuel->getBat());

        return $this->servir($fichiers, $visuel->getAccordFichier(), $visuel->getBat(), sprintf('v%d-accord', $visuel->getVersion()));
    }

    #[Route('/image/{id}', name: 'app_bat_image_fichier', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function fichierImage(BatImage $image, FichiersBat $fichiers): Response
    {
        $bat = $image->getVisuel()->getBat();
        $this->exigerVue($this->utilisateur(), $bat);

        return $this->servir($fichiers, $image->getFichier(), $bat, sprintf('v%d-visuel%d', $image->getVisuel()->getVersion(), $image->getOrdre()));
    }

    private function servir(FichiersBat $fichiers, ?string $nom, Bat $bat, string $suffixe): Response
    {
        $chemin = $nom !== null ? $fichiers->chemin($nom) : null;
        if ($chemin === null) {
            throw $this->createNotFoundException('Fichier introuvable.');
        }

        $reponse = new BinaryFileResponse($chemin);
        $reponse->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, sprintf(
            'BAT-%s-%s.%s', str_replace('/', '-', $bat->getNumero()), $suffixe, pathinfo($chemin, \PATHINFO_EXTENSION)
        ));
        $reponse->headers->set('X-Content-Type-Options', 'nosniff');
        $reponse->setPrivate();

        return $reponse;
    }

    /** @return array{support: string, taille: string, emplacement: string, quantite: string} */
    private function textesImage(Request $request): array
    {
        $r = $request->request;

        return [
            'support'     => (string) $r->get('support'),
            'taille'      => (string) $r->get('taille'),
            'emplacement' => (string) $r->get('emplacement'),
            'quantite'    => (string) $r->get('quantite'),
        ];
    }

    /** Contrôle le jeton, exécute l'action et ramène à la fiche (ou à la liste si elle n'est plus visible). */
    private function agir(Bat $bat, Request $request, string $succes, callable $action, ?string $ancre = null): Response
    {
        $user = $this->utilisateur();
        $this->exigerVue($user, $bat);

        if ($this->jetonValide($request, 'bat_' . $bat->getId())) {
            try {
                $action($user);
                $this->addFlash('success', $succes);
            } catch (BatException $e) {
                $this->addFlash('danger', $e->getMessage());
            }
        }

        return $this->droits->peutVoir($user, $bat)
            ? $this->redirectToRoute('app_bat_fiche', ['id' => $bat->getId(), '_fragment' => $ancre])
            : $this->redirectToRoute('app_bat_liste');
    }

    private function jetonValide(Request $request, string $id): bool
    {
        if ($this->isCsrfTokenValid($id, (string) $request->request->get('_token'))) {
            return true;
        }
        // Un envoi qui dépasse la limite du serveur arrive vide, donc sans jeton.
        $this->addFlash('danger', $request->request->count() === 0
            ? 'Rien n\'a été reçu : le fichier est sans doute trop lourd (20 Mo au maximum).'
            : 'La page a expiré. Recommencez.');

        return false;
    }

    private function exigerVue(User $user, Bat $bat): void
    {
        if (!$this->droits->peutVoir($user, $bat)) {
            throw $this->createAccessDeniedException();
        }
    }

    private function utilisateur(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
