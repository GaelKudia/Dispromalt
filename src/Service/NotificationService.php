<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Notification;
use App\Entity\User;
use App\Repository\NotificationRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Point d'entrée unique pour notifier un utilisateur :
 *  1. la notification est enregistrée en base (cloche dans l'application) ;
 *  2. puis envoyée en Web Push sur les appareils abonnés.
 *
 * Un échec Push n'annule jamais la notification enregistrée.
 */
class NotificationService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly NotificationRepository $notificationRepository,
        private readonly UserRepository $userRepository,
        // Chargé seulement au premier envoi : des clés VAPID absentes ou invalides
        // ne doivent pas empêcher l'application (ni la cloche) de fonctionner.
        #[Autowire(lazy: true)]
        private readonly WebPushService $webPushService,
        private readonly RoleHierarchyInterface $roleHierarchy,
        private readonly LoggerInterface $logger,
        private readonly NotificationJeton $jeton,
    ) {
    }

    public function notifyUser(
        User $user,
        string $title,
        string $message,
        string $type = 'info',
        ?string $url = null,
        bool $sendPush = true
    ): Notification {
        $created = $this->createAndPush([$user], $title, $message, $type, $url, $sendPush, null, true);

        return $created[0];
    }

    /**
     * Envoie une notification à tous les utilisateurs actifs ayant l'un des rôles demandés.
     * La hiérarchie des rôles est prise en compte (ex. ROLE_CHEF_COMPTA reçoit ce qui vise ROLE_COMPTA).
     * Les administrateurs ne reçoivent que ce qui vise explicitement ROLE_ADMIN.
     */
    public function notifyRoles(
        array $roles,
        string $title,
        string $message,
        string $type = 'info',
        ?string $url = null,
        bool $sendPush = true,
        ?User $except = null
    ): int {
        return count($this->createAndPush(
            $this->findUsersWithRoles($roles),
            $title,
            $message,
            $type,
            $url,
            $sendPush,
            $except
        ));
    }

    /**
     * Envoie une notification à plusieurs utilisateurs (doublons et comptes inactifs ignorés).
     */
    public function notifyUsers(
        iterable $users,
        string $title,
        string $message,
        string $type = 'info',
        ?string $url = null,
        bool $sendPush = true,
        ?User $except = null
    ): int {
        return count($this->createAndPush($users, $title, $message, $type, $url, $sendPush, $except));
    }

    /**
     * @return User[]
     */
    public function findUsersWithRoles(array $roles): array
    {
        $wantsAdmin = in_array('ROLE_ADMIN', $roles, true);
        $result = [];

        foreach ($this->userRepository->findBy(['actif' => true]) as $user) {
            $ownRoles = $user->getRoles();

            if (!$wantsAdmin && in_array('ROLE_ADMIN', $ownRoles, true)) {
                continue;
            }

            $reachable = $this->roleHierarchy->getReachableRoleNames($ownRoles);
            if (array_intersect($roles, $reachable) !== []) {
                $result[] = $user;
            }
        }

        return $result;
    }

    /**
     * @return Notification[]
     */
    private function createAndPush(
        iterable $users,
        string $title,
        string $message,
        string $type,
        ?string $url,
        bool $sendPush,
        ?User $except,
        bool $includeInactive = false
    ): array {
        $recipients = [];
        foreach ($users as $user) {
            if (!$user instanceof User || $user->getId() === null) {
                continue;
            }
            if (!$includeInactive && !$user->isActif()) {
                continue;
            }
            if ($except !== null && $except->getId() === $user->getId()) {
                continue;
            }
            $recipients[$user->getId()] = $user;
        }

        if ($recipients === []) {
            return [];
        }

        $notifications = [];
        $parDestinataire = [];
        foreach ($recipients as $user) {
            $notification = (new Notification())
                ->setUser($user)
                ->setTitle($title)
                ->setMessage($message)
                ->setType($type)
                ->setUrl($url);

            $this->entityManager->persist($notification);
            $notifications[] = $notification;
            $parDestinataire[$user->getId()] = $notification;
        }

        // Une seule écriture en base pour tous les destinataires.
        $this->entityManager->flush();

        if ($sendPush) {
            foreach ($recipients as $user) {
                if (!$user->isActif()) {
                    continue;
                }

                try {
                    $enregistree = $parDestinataire[$user->getId()] ?? null;
                    $id = $enregistree?->getId();
                    $this->webPushService->sendNotification($user, $title, $message, [
                        // Une seule pile par appareil : le service worker regroupe les
                        // notifications non lues (« 3 nouvelles notifications »).
                        'tag'   => 'dispromalt-alertes',
                        'data'  => [
                            'type'           => $type,
                            'url'            => $url ?? '/dashboard',
                            'notificationId' => $id,
                            'jeton'          => $id !== null ? $this->jeton->pour($id, (int) $user->getId()) : null,
                        ],
                    ]);
                } catch (\Throwable $e) {
                    $this->logger->error('Notification enregistrée mais push impossible', [
                        'user_id' => $user->getId(),
                        'error'   => $e->getMessage(),
                    ]);
                }
            }
        }

        return $notifications;
    }
}
