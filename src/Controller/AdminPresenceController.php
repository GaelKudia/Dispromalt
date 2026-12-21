<?php

namespace App\Controller;

use App\Entity\Agent;
use App\Entity\CodeActivation;
use App\Entity\User;
use App\Exception\PresenceException;
use App\Repository\AgentRepository;
use App\Repository\AppareilPointageRepository;
use App\Repository\UserRepository;
use App\Service\Presence\ActivationTelephone;
use App\Service\Presence\GenerateurQr;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Administration des présences (ROLE_ADMIN) :
 *  - désigner le ou les comptables gestionnaires (ROLE_GESTION_PRESENCE) ;
 *  - activer / désactiver les téléphones des agents.
 *
 * Attention : access_control laisse ^/admin en PUBLIC_ACCESS, la protection
 * repose donc sur l'attribut IsGranted de la classe.
 */
#[Route('/admin/presences')]
#[IsGranted('ROLE_ADMIN')]
class AdminPresenceController extends AbstractController
{
    /** Rôles stockés qui font d'un utilisateur un comptable éligible. */
    private const ROLES_COMPTABLES = ['ROLE_COMPTA', 'ROLE_CHEF_COMPTA', 'ROLE_ADJOINT_CHEF_COMPTA'];

    private const SESSION_CODES = 'presence_codes_activation';

    #[Route('', name: 'app_admin_presences', methods: ['GET'])]
    public function index(UserRepository $users, AgentRepository $agents, AppareilPointageRepository $appareils): Response
    {
        $gestionnaires = [];
        $eligibles = [];
        foreach ($users->findBy([], ['email' => 'ASC']) as $u) {
            $roles = $u->getRoles();
            if (in_array('ROLE_GESTION_PRESENCE', $roles, true)) {
                $gestionnaires[] = $u;
            } elseif ($u->isActif() && array_intersect(self::ROLES_COMPTABLES, $roles) !== []) {
                $eligibles[] = $u;
            }
        }

        return $this->render('presence/admin/index.html.twig', [
            'gestionnaires' => $gestionnaires,
            'eligibles'     => $eligibles,
            'agents'        => $agents->actifs(Agent::MODE_SMARTPHONE),
            'telephones'    => $appareils->actifsParAgent(),
        ]);
    }

    #[Route('/gestionnaire/designer', name: 'app_admin_presence_designer', methods: ['POST'])]
    public function designer(Request $request, UserRepository $users, EntityManagerInterface $em): Response
    {
        $user = $users->find($request->request->getInt('user_id'));

        if (!$this->isCsrfTokenValid('designer_gestionnaire', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Jeton de sécurité invalide, recommencez.');
        } elseif ($user === null || array_intersect(self::ROLES_COMPTABLES, $user->getRoles()) === []) {
            $this->addFlash('danger', 'Choisissez un comptable de la liste.');
        } else {
            $roles = array_filter($user->getRoles(), static fn (string $r) => $r !== 'ROLE_USER'); // ROLE_USER est ajouté par User::getRoles()
            $user->setRoles(array_values(array_unique([...$roles, 'ROLE_GESTION_PRESENCE'])));
            $em->flush();
            $this->addFlash('success', sprintf('%s gère désormais les présences.', $user->getEmail()));
        }

        return $this->redirectToRoute('app_admin_presences');
    }

    #[Route('/gestionnaire/{id}/retirer', name: 'app_admin_presence_retirer', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function retirer(User $user, Request $request, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('retirer_gestionnaire_' . $user->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Jeton de sécurité invalide, recommencez.');
        } else {
            $roles = array_filter($user->getRoles(), static fn (string $r) => $r !== 'ROLE_GESTION_PRESENCE' && $r !== 'ROLE_USER');
            $user->setRoles(array_values($roles));
            $em->flush();
            $this->addFlash('success', sprintf('%s ne gère plus les présences.', $user->getEmail()));
        }

        return $this->redirectToRoute('app_admin_presences');
    }

    #[Route('/agents/{id}/activer', name: 'app_admin_presence_activer', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function genererActivation(Agent $agent, Request $request, ActivationTelephone $activation): Response
    {
        if (!$this->isCsrfTokenValid('activer_telephone_' . $agent->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Jeton de sécurité invalide, recommencez.');

            return $this->redirectToRoute('app_admin_presences');
        }

        try {
            $admin = $this->getUser();
            $resultat = $activation->genererCode($agent, $admin instanceof User ? $admin : null);
        } catch (PresenceException $e) {
            $this->addFlash('danger', $e->getMessage());

            return $this->redirectToRoute('app_admin_presences');
        }

        // Le code en clair n'est gardé que dans la session de l'admin, le temps de l'afficher.
        $session = $request->getSession();
        $codes = $session->get(self::SESSION_CODES, []);
        $codes[$resultat['activation']->getId()] = $resultat['code'];
        $session->set(self::SESSION_CODES, array_slice($codes, -10, null, true));

        return $this->redirectToRoute('app_admin_presence_activation', ['id' => $resultat['activation']->getId()]);
    }

    #[Route('/activation/{id}', name: 'app_admin_presence_activation', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function afficherActivation(CodeActivation $activation, Request $request, GenerateurQr $qr, ClockInterface $horloge): Response
    {
        $code = $request->getSession()->get(self::SESSION_CODES, [])[$activation->getId()] ?? null;
        $utilisable = $code !== null && $activation->estUtilisable($horloge->now());

        $lien = $utilisable
            ? $this->generateUrl('app_pointage_activer', ['code' => $code], UrlGeneratorInterface::ABSOLUTE_URL)
            : null;

        return $this->render('presence/admin/activation.html.twig', [
            'activation' => $activation,
            'qr'         => $lien !== null ? $qr->svgDataUri($lien) : null,
            'secondes'   => max(0, $activation->getExpireLe()->getTimestamp() - $horloge->now()->getTimestamp()),
        ]);
    }

    #[Route('/activation/{id}/etat', name: 'app_admin_presence_activation_etat', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function etatActivation(CodeActivation $activation, ClockInterface $horloge): JsonResponse
    {
        $etat = match (true) {
            $activation->getUtiliseLe() !== null           => 'active',
            $activation->estUtilisable($horloge->now())     => 'en_attente',
            default                                         => 'expire',
        };

        return $this->json(['etat' => $etat]);
    }

    #[Route('/agents/{id}/desactiver-telephone', name: 'app_admin_presence_revoquer', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function revoquer(Agent $agent, Request $request, ActivationTelephone $activation): Response
    {
        if (!$this->isCsrfTokenValid('revoquer_telephone_' . $agent->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Jeton de sécurité invalide, recommencez.');
        } else {
            $admin = $this->getUser();
            $n = $activation->revoquer($agent, $admin instanceof User ? $admin : null);
            $this->addFlash($n > 0 ? 'success' : 'info', $n > 0
                ? sprintf('Téléphone de %s désactivé : il ne peut plus pointer.', $agent->getNom())
                : sprintf('%s n\'avait pas de téléphone actif.', $agent->getNom()));
        }

        return $this->redirectToRoute('app_admin_presences');
    }
}
