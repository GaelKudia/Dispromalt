<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Repository\NotificationRepository;
use App\Service\NotificationJeton;
use App\Twig\AssetVersionExtension;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/notifications')]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
class NotificationController extends AbstractController
{
    public function __construct(
        private readonly NotificationRepository $repository,
        private readonly EntityManagerInterface $entityManager,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly NotificationJeton $jeton,
        private readonly AssetVersionExtension $assets,
    ) {
    }

    private function currentUser(): User
    {
        $user = $this->getUser();

        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    private function validCsrf(Request $request): bool
    {
        $token = new CsrfToken(
            'notifications',
            (string) $request->headers->get('X-CSRF-TOKEN', '')
        );

        return $this->csrfTokenManager->isTokenValid($token);
    }

    #[Route('', name: 'api_notifications_list', methods: ['GET'])]
    public function index(): JsonResponse
    {
        $user = $this->currentUser();
        $notifications = $this->repository->findRecentForUser($user, 30);

        $items = [];

        foreach ($notifications as $notification) {
            $items[] = [
                'id' => $notification->getId(),
                'title' => $notification->getTitle(),
                'message' => $notification->getMessage(),
                'type' => $notification->getType(),
                'url' => $notification->getUrl(),
                'read' => $notification->isRead(),
                'createdAt' => $notification->getCreatedAt()->format(DATE_ATOM),
            ];
        }

        return $this->json([
            'notifications' => $items,
            'unread' => $this->repository->countUnreadForUser($user),
            // Une page restée ouverte après une mise en ligne se recharge seule (voir notifications.js).
            'version' => $this->assets->version('js/notifications.js'),
        ]);
    }

    #[Route('/{id}/read', name: 'api_notification_read', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function markRead(int $id, Request $request): JsonResponse
    {
        if (!$this->validCsrf($request)) {
            return $this->json(['error' => 'Jeton de sécurité invalide.'], 403);
        }

        $notification = $this->repository->findOwnedNotification(
            $id,
            $this->currentUser()
        );

        if (!$notification) {
            return $this->json(['error' => 'Notification introuvable.'], 404);
        }

        $notification->markAsRead();
        $this->entityManager->flush();

        return $this->json(['success' => true]);
    }

    /**
     * Bouton « Marquer comme lu » d'une notification push (appelé par le service worker,
     * qui n'a pas le jeton CSRF de la page : la notification emporte son propre jeton).
     */
    #[Route('/{id}/lu-depuis-push', name: 'api_notification_lu_push', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function markReadFromPush(int $id, Request $request): JsonResponse
    {
        $user = $this->currentUser();
        if (!$this->jeton->valide((string) $request->headers->get('X-Notification-Jeton', ''), $id, (int) $user->getId())) {
            return $this->json(['error' => 'Jeton de sécurité invalide.'], 403);
        }

        $notification = $this->repository->findOwnedNotification($id, $user);
        if (!$notification) {
            return $this->json(['error' => 'Notification introuvable.'], 404);
        }

        $notification->markAsRead();
        $this->entityManager->flush();

        return $this->json(['success' => true]);
    }

    #[Route('/read-all', name: 'api_notifications_read_all', methods: ['POST'])]
    public function markAllRead(Request $request): JsonResponse
    {
        if (!$this->validCsrf($request)) {
            return $this->json(['error' => 'Jeton de sécurité invalide.'], 403);
        }

        $count = $this->repository->markAllAsReadForUser($this->currentUser());

        return $this->json([
            'success' => true,
            'updated' => $count,
        ]);
    }
}
