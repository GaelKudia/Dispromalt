<?php

namespace App\Service;

use App\Entity\Devis;
use App\Entity\User;
use App\Repository\PushSubscriptionRepository;
use Psr\Log\LoggerInterface;
use WebPush\Notification;
use WebPush\WebPush;

class WebPushService
{
    public function __construct(
        private readonly WebPush $webPush,
        private readonly PushSubscriptionRepository $repository,
        private readonly LoggerInterface $logger
    ) {}

    public function sendNotification(User $user, string $title, string $body, array $options = []): int
    {
        $subscriptions = $this->repository->findBy(['user' => $user]);
        if (empty($subscriptions)) {
            $this->logger->warning('Aucun abonnement push pour cet utilisateur', ['user_id' => $user->getId()]);
            return 0;
        }

        // Titre sans émoji de tête (« 💰 Votre devis… ») : la notification porte déjà le logo.
        $title = trim((string) preg_replace('/^[\p{So}\p{Sk}\x{FE0F}\x{200D}\s]+/u', '', $title));
        $payload = array_merge([
            'title' => $title,
            'body'  => $body,
            // Logo de l'application, et silhouette blanche pour la barre d'état d'Android
            'icon'  => '/images/icons/app-192.png',
            'badge' => '/images/icons/badge-96.png',
        ], $options);
        // TTL 24 h : un téléphone en veille ou hors ligne reçoit le message à son réveil
        // (avec le TTL 0 par défaut, le message était perdu si l'appareil n'était pas joignable).
        // Urgence haute : livraison immédiate même en mode économie d'énergie (Android Doze).
        $notification = Notification::create()
            ->withPayload(json_encode($payload))
            ->withTTL(86400)
            ->highUrgency();

        $sentCount = 0;
        foreach ($subscriptions as $entity) {
            $endpoint = $entity->getEndpoint();

            if (empty($entity->getPublicKey()) || empty($entity->getAuthToken())) {
                $this->logger->error('Abonnement push incomplet (clés manquantes)', [
                    'subscription_id' => $entity->getId(),
                    'endpoint'        => substr((string) $endpoint, 0, 80),
                ]);
                continue;
            }

            try {
                $report = $this->webPush->send($notification, $entity->toWebPushSubscription());

                if ($report->isSuccess()) {
                    $entity->setLastUsedAt(new \DateTimeImmutable());
                    $sentCount++;
                    $this->logger->info('Notification push envoyée', [
                        'subscription_id' => $entity->getId(),
                        'endpoint'        => substr((string) $endpoint, 0, 80),
                    ]);
                } elseif ($report->isSubscriptionExpired()) {
                    $this->repository->remove($entity);
                    $this->logger->info('Abonnement push expiré supprimé', [
                        'endpoint' => substr((string) $endpoint, 0, 80),
                    ]);
                } elseif ($report->getStatusCode() === 403) {
                    // RFC 8292 §4.2 : 403 = la clé VAPID du serveur ne correspond pas à celle de
                    // l'abonnement (clés changées). Cet abonnement ne recevra plus jamais rien :
                    // on le supprime, le navigateur se réabonne avec la nouvelle clé.
                    $this->repository->remove($entity);
                    $this->logger->warning('Abonnement push créé avec une ancienne clé VAPID supprimé', [
                        'subscription_id' => $entity->getId(),
                        'endpoint'        => substr((string) $endpoint, 0, 80),
                    ]);
                } else {
                    $this->logger->error('Échec envoi push (rapport)', [
                        'subscription_id' => $entity->getId(),
                        'endpoint'        => substr((string) $endpoint, 0, 80),
                        'http_status'     => $report->getStatusCode(),
                        'error_message'   => $report->getErrorMessage(),
                        'client_error'    => $report->isClientError(),
                        'server_error'    => $report->isServerError(),
                        'transport_error' => $report->isTransportError(),
                        'retryable'       => $report->isRetryable(),
                    ]);
                }
            } catch (\Throwable $e) {
                $this->logger->error('Échec envoi push (exception)', [
                    'subscription_id' => $entity->getId(),
                    'endpoint'        => substr((string) $endpoint, 0, 80),
                    'error'           => $e->getMessage(),
                ]);
            }
        }

        $this->repository->getEntityManager()->flush();
        $this->logger->info('Bilan envoi push', [
            'user_id' => $user->getId(),
            'total'   => count($subscriptions),
            'success' => $sentCount,
        ]);

        return $sentCount;
    }

    public function notifyDevisDecaisse(Devis $devis): int
    {
        $user = $devis->getUser();
        if (!$user) {
            $this->logger->warning('Devis #' . $devis->getId() . ' sans utilisateur, notification ignorée.');
            return 0;
        }

        $montant = number_format((float) $devis->getMontant(), 2, ',', ' ') . ' ' . $devis->getDevise();
        $title   = sprintf('Devis #%d décaissé', $devis->getId());
        $body    = sprintf('%s. Vous pouvez venir retirer l\'argent à la caisse.', $montant);

        return $this->sendNotification($user, $title, $body, [
            'tag'   => 'dispromalt-alertes',
            'data'  => [
                'type'    => 'devis_decaisse',
                'devisId' => $devis->getId(),
                'url'     => '/dashboard?tab=caisse',
            ],
        ]);
    }
}