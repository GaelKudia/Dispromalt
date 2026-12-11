<?php

namespace App\Controller;

use App\Entity\PushSubscription;
use App\Repository\PushSubscriptionRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/push')]
class PushSubscriptionController extends AbstractController
{
    public function __construct(
        private readonly PushSubscriptionRepository $repository,
        #[Autowire('%env(WEBPUSH_PUBLIC_KEY)%')]
        private readonly string $vapidPublicKey
    ) {}

    /**
     * Clé publique VAPID — nécessaire au JS pour s'abonner.
     * Accessible sans être connecté (le JS en a besoin avant login).
     */
    #[Route('/public-key', name: 'push_public_key', methods: ['GET'])]
    public function getPublicKey(): JsonResponse
    {
        return new JsonResponse([
            'publicKey' => $this->vapidPublicKey,
        ]);
    }

    /**
     * Enregistre (ou met à jour) un abonnement push pour l'utilisateur connecté.
     * Idempotent : si l'endpoint existe déjà, on met juste à jour user + lastUsedAt.
     */
    #[Route('/subscribe', name: 'push_subscribe', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function subscribe(Request $request): JsonResponse
    {
        $user = $this->getUser();

        $data = json_decode($request->getContent(), true);
        if (!is_array($data) || empty($data['endpoint'])) {
            return new JsonResponse(
                ['error' => 'Endpoint manquant ou JSON invalide'],
                Response::HTTP_BAD_REQUEST
            );
        }

        $endpoint = $data['endpoint'];
        $p256dh   = $data['keys']['p256dh'] ?? null;
        $auth     = $data['keys']['auth']   ?? null;

        // WebPush exige les deux clés pour fonctionner. Sans elles, l'envoi échouera plus tard.
        if (!$p256dh || !$auth) {
            return new JsonResponse(
                ['error' => 'Clés p256dh et auth obligatoires'],
                Response::HTTP_BAD_REQUEST
            );
        }

        $existing = $this->repository->findByEndpoint($endpoint);
        if ($existing) {
            // Mise à jour : on rattache au user actuel (utile si le même navigateur
            // a été utilisé par un autre compte précédemment).
            $existing->setUser($user);
            $existing->setPublicKey($p256dh);
            $existing->setAuthToken($auth);
            $existing->setContentEncoding($data['contentEncoding'] ?? 'aes128gcm');
            $existing->setLastUsedAt(new \DateTimeImmutable());
            $this->repository->save($existing, true);

            return new JsonResponse(
                ['message' => 'Subscription already existed — updated', 'id' => $existing->getId()],
                Response::HTTP_OK
            );
        }

        $subscription = new PushSubscription();
        $subscription->setUser($user);
        $subscription->setEndpoint($endpoint);
        $subscription->setPublicKey($p256dh);
        $subscription->setAuthToken($auth);
        $subscription->setContentEncoding($data['contentEncoding'] ?? 'aes128gcm');
        $subscription->setLastUsedAt(new \DateTimeImmutable());

        $this->repository->save($subscription, true);

        return new JsonResponse(
            ['message' => 'Subscription saved', 'id' => $subscription->getId()],
            Response::HTTP_CREATED
        );
    }

    /**
     * Supprime un abonnement. Appelé quand l'utilisateur clique sur
     * « Désactiver les notifications » dans son navigateur / profil.
     */
    #[Route('/unsubscribe', name: 'push_unsubscribe', methods: ['DELETE', 'POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function unsubscribe(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        if (!is_array($data) || empty($data['endpoint'])) {
            return new JsonResponse(
                ['error' => 'Endpoint manquant'],
                Response::HTTP_BAD_REQUEST
            );
        }

        $subscription = $this->repository->findByEndpoint($data['endpoint']);
        if (!$subscription) {
            return new JsonResponse(['message' => 'Nothing to delete'], Response::HTTP_OK);
        }

        // Sécurité : seul le propriétaire peut supprimer son abonnement
        if ($subscription->getUser() !== $this->getUser()) {
            return new JsonResponse(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $this->repository->remove($subscription, true);

        return new JsonResponse(['message' => 'Subscription removed'], Response::HTTP_OK);
    }

    /**
     * Indique si l'utilisateur connecté a au moins un abonnement actif.
     * Utile côté JS pour éviter de re-prompter si déjà abonné.
     */
    #[Route('/status', name: 'push_status', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function status(): JsonResponse
    {
        $count = $this->repository->count(['user' => $this->getUser()]);

        return new JsonResponse([
            'subscribed'    => $count > 0,
            'subscriptions' => $count,
        ]);
    }
}