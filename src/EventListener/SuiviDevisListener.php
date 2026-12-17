<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Devis;
use App\Entity\SuiviDevis;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Garde la trace de chaque étape d'un devis (création et changement de statut),
 * dans la même transaction : aucun contrôleur ne peut oublier de l'écrire.
 */
#[AsDoctrineListener(event: Events::onFlush)]
class SuiviDevisListener
{
    public function __construct(private readonly Security $security)
    {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $em  = $args->getObjectManager();
        $uow = $em->getUnitOfWork();

        $etapes = [];
        foreach ($uow->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof Devis) {
                $etapes[] = $entity;
            }
        }
        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            if ($entity instanceof Devis) {
                $statut = $uow->getEntityChangeSet($entity)['statut'] ?? null;
                if ($statut !== null && $statut[0] !== $statut[1]) {
                    $etapes[] = $entity;
                }
            }
        }

        if ($etapes === []) {
            return;
        }

        $acteur = $this->security->getUser();
        if ($acteur instanceof User && !$em->contains($acteur)) {
            // Utilisateur détaché (après un clear()) : sans référence gérée, le flush échouerait.
            $acteur = $em->getReference(User::class, $acteur->getId());
        }
        $meta   = $em->getClassMetadata(SuiviDevis::class);
        foreach ($etapes as $devis) {
            $suivi = new SuiviDevis($devis, (string) $devis->getStatut(), $acteur instanceof User ? $acteur : null, $devis->getMotifRejet());
            $em->persist($suivi);
            $uow->computeChangeSet($meta, $suivi);
        }
    }
}
