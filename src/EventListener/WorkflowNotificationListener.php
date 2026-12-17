<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\User;
use App\Service\WorkflowNotifier;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Détecte tout changement du champ « statut » (demande, devis, bon de sortie, visite)
 * et déclenche les notifications correspondantes.
 *
 *  - onFlush    : on repère les entités créées / dont le statut change ;
 *  - postFlush  : la transaction est validée → on les met en file d'attente ;
 *  - terminate  : la réponse est déjà envoyée à l'utilisateur → on notifie
 *                 (l'envoi Web Push ne ralentit donc pas l'action).
 *
 * Une erreur de notification n'empêche jamais l'action métier : elle est journalisée.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
#[AsEventListener(event: KernelEvents::TERMINATE, method: 'dispatchPending')]
#[AsEventListener(event: ConsoleEvents::TERMINATE, method: 'dispatchPending')]
class WorkflowNotificationListener implements ResetInterface
{
    /** @var array<string, array{entity: object, statut: string, actor: ?User, ancien: ?string}> */
    private array $collected = [];

    /** @var array<string, array{entity: object, statut: string, actor: ?User, ancien: ?string, differe: ?EntityManagerInterface}> */
    private array $pending = [];

    private bool $dispatching = false;

    public function __construct(
        private readonly WorkflowNotifier $notifier,
        private readonly Security $security,
        private readonly LoggerInterface $logger
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        // Un flush précédent qui a échoué ne doit pas laisser de restes.
        $this->collected = [];

        if ($this->dispatching) {
            return;
        }

        $uow   =$args->getObjectManager()->getUnitOfWork();
        $actor = $this->security->getUser();
        $actor = $actor instanceof User ? $actor : null;

        foreach ($uow->getScheduledEntityInsertions() as $entity) {
            if ($this->notifier->supports($entity) && method_exists($entity, 'getStatut')) {
                $this->collect($entity, $entity->getStatut(), $actor, null);
            }
        }

        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            if (!$this->notifier->supports($entity)) {
                continue;
            }

            $changes = $uow->getEntityChangeSet($entity);
            if (isset($changes['statut']) && $changes['statut'][0] !== $changes['statut'][1]) {
                $this->collect($entity, $changes['statut'][1], $actor, $changes['statut'][0]);
            }
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        // Si le flush a lieu dans une transaction ouverte par le code (beginTransaction),
        // rien n'est encore validé : un rollback peut suivre. Ces notifications seront
        // revérifiées en base avant l'envoi.
        $em      = $args->getObjectManager();
        $differe = $em->getConnection()->isTransactionActive() ? $em : null;

        foreach ($this->collected as $item) {
            $key = get_class($item['entity']) . '#' . spl_object_id($item['entity']) . '#' . $item['statut'];
            $this->pending[$key] = $item + ['differe' => $differe];
        }
        $this->collected = [];
    }

    public function dispatchPending(): void
    {
        if ($this->dispatching || $this->pending === []) {
            return;
        }

        $this->dispatching = true;
        $items = $this->pending;
        $this->pending = [];

        try {
            foreach ($items as $item) {
                try {
                    if ($item['differe'] !== null && !$this->statutEnregistre($item['differe'], $item['entity'], $item['statut'])) {
                        continue; // transaction annulée : le changement de statut n'a pas eu lieu
                    }
                    $this->notifier->onStatusChanged($item['entity'], $item['statut'], $item['actor'], $item['ancien']);
                } catch (\Throwable $e) {
                    $this->logger->error('Notification de workflow impossible', [
                        'entity' => get_class($item['entity']),
                        'id'     => method_exists($item['entity'], 'getId') ? $item['entity']->getId() : null,
                        'statut' => $item['statut'],
                        'error'  => $e->getMessage(),
                    ]);
                }
            }
        } finally {
            $this->dispatching = false;
        }
    }

    public function reset(): void
    {
        $this->collected = [];
        $this->pending = [];
        $this->dispatching = false;
    }

    /** Relit le statut en base (hors cache Doctrine) pour savoir si le changement a bien été validé. */
    private function statutEnregistre(EntityManagerInterface $em, object $entity, string $statut): bool
    {
        if (!method_exists($entity, 'getId') || $entity->getId() === null) {
            return false;
        }

        $meta = $em->getClassMetadata(get_class($entity));
        $conn = $em->getConnection();

        $enBase = $conn->fetchOne(
            sprintf(
                'SELECT %s FROM %s WHERE %s = ?',
                $conn->quoteIdentifier($meta->getColumnName('statut')),
                $conn->quoteIdentifier($meta->getTableName()),
                $conn->quoteIdentifier($meta->getSingleIdentifierColumnName())
            ),
            [$entity->getId()]
        );

        return $enBase === $statut;
    }

    private function collect(object $entity, mixed $statut, ?User $actor, mixed $ancien): void
    {
        if (!is_string($statut) || $statut === '') {
            return;
        }

        $this->collected[get_class($entity) . '#' . spl_object_id($entity)] = [
            'entity' => $entity,
            'statut' => $statut,
            'actor'  => $actor,
            'ancien' => is_string($ancien) ? $ancien : null,
        ];
    }
}
