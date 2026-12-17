<?php

declare(strict_types=1);

namespace App\Service\Presence;

use App\Entity\Agent;
use App\Entity\AppareilPointage;
use App\Entity\CodeActivation;
use App\Entity\User;
use App\Exception\PresenceException;
use App\Repository\AppareilPointageRepository;
use App\Repository\CodeActivationRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Activation des téléphones des agents, réservée aux administrateurs.
 *
 *  1. l'admin génère un code pour un agent (QR affiché à l'écran, valable 10 minutes, usage unique) ;
 *  2. l'agent le scanne et confirme sur son téléphone ;
 *  3. le téléphone reçoit un jeton durable (cookie) qui ne sert qu'à pointer.
 *
 * Règles : un agent a un seul téléphone actif (réactiver remplace l'ancien) ;
 * un téléphone déjà activé pour un agent ne peut pas l'être pour un autre.
 */
class ActivationTelephone
{
    public const DUREE_CODE_MINUTES = 10;

    /** Nom et durée du cookie du téléphone (400 jours : plafond imposé par Chrome). */
    public const COOKIE = 'dispro_pointage';
    public const DUREE_COOKIE_JOURS = 400;
    public const CHEMIN_COOKIE = '/pointage';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AppareilPointageRepository $appareils,
        private readonly CodeActivationRepository $codes,
        private readonly ClockInterface $horloge,
    ) {
    }

    public static function empreinte(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /**
     * Instant courant ramené au fuseau par défaut de PHP : c'est dans ce fuseau que Doctrine
     * relit les DATETIME, l'aller-retour en base ne décale donc jamais l'expiration.
     */
    private function maintenant(): \DateTimeImmutable
    {
        return $this->horloge->now()->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    private static function secretAleatoire(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /**
     * Crée un code d'activation pour l'agent ; les codes précédents encore en attente sont annulés.
     *
     * @return array{code: string, activation: CodeActivation} le code en clair n'est jamais stocké
     */
    public function genererCode(Agent $agent, ?User $admin): array
    {
        if (!$agent->isActif()) {
            throw new PresenceException(sprintf('L\'agent %s est désactivé.', $agent->getNom()));
        }
        if ($agent->getModePointage() !== Agent::MODE_SMARTPHONE) {
            throw new PresenceException(sprintf('L\'agent %s n\'est pas en mode « smartphone » : il est pointé par la guérite ou par le comptable.', $agent->getNom()));
        }

        foreach ($this->codes->enAttentePourAgent($agent) as $ancien) {
            $ancien->annuler();
        }

        $maintenant = $this->maintenant();
        $code       = self::secretAleatoire();
        $activation = new CodeActivation(
            $agent,
            self::empreinte($code),
            $maintenant,
            $maintenant->modify(sprintf('+%d minutes', self::DUREE_CODE_MINUTES)),
            $admin
        );

        $this->em->persist($activation);
        $this->em->flush();

        return ['code' => $code, 'activation' => $activation];
    }

    /** Code encore utilisable (sans le consommer), pour afficher la page de confirmation. */
    public function codeUtilisable(string $code): ?CodeActivation
    {
        $activation = $this->codes->pourEmpreinte(self::empreinte($code));

        return $activation !== null && $activation->estUtilisable($this->maintenant()) ? $activation : null;
    }

    /**
     * Consomme le code et enregistre le téléphone.
     *
     * @param string|null $jetonExistant jeton déjà présent dans le cookie du téléphone
     *
     * @return array{agent: Agent, jeton: string} jeton à poser dans le cookie
     */
    public function activer(string $code, ?string $jetonExistant, ?string $navigateur): array
    {
        // Transaction gérée à la main : wrapInTransaction() fermerait l'EntityManager
        // sur une simple erreur métier (code expiré…), ce qui casserait la suite de la requête.
        $connexion = $this->em->getConnection();
        $connexion->beginTransaction();
        try {
            $activation = $this->codes->pourEmpreinte(self::empreinte($code));
            if ($activation === null) {
                throw new PresenceException('Code d\'activation inconnu.');
            }

            // Verrou : deux confirmations simultanées du même code n'activent qu'un téléphone.
            $this->em->lock($activation, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($activation);

            $maintenant = $this->maintenant();
            if (!$activation->estUtilisable($maintenant)) {
                throw new PresenceException('Ce code d\'activation a expiré ou a déjà servi. Demandez-en un nouveau à l\'administrateur.');
            }

            $agent = $activation->getAgent();
            if (!$agent->isActif() || $agent->getModePointage() !== Agent::MODE_SMARTPHONE) {
                throw new PresenceException('Cet agent ne pointe plus par smartphone. Contactez l\'administrateur.');
            }

            $dejaLie = $this->appareilPourJeton($jetonExistant);
            if ($dejaLie !== null && $dejaLie->getAgent() !== $agent) {
                throw new PresenceException(sprintf(
                    'Ce téléphone est déjà activé pour %s. Un téléphone ne peut pointer que pour un seul agent : l\'administrateur doit d\'abord le désactiver.',
                    $dejaLie->getAgent()->getNom()
                ));
            }

            foreach ($this->appareils->actifsPourAgent($agent) as $ancien) {
                $ancien->revoquer($activation->getCreePar());
            }

            $jeton = self::secretAleatoire();
            $this->em->persist(new AppareilPointage($agent, self::empreinte($jeton), $activation->getCreePar(), $navigateur));
            $activation->marquerUtilise($maintenant);
            $this->em->flush();

            $connexion->commit();

            return ['agent' => $agent, 'jeton' => $jeton];
        } catch (\Throwable $e) {
            $connexion->rollBack();
            throw $e;
        }
    }

    /** Téléphone actif correspondant au jeton du cookie, ou null. */
    public function appareilPourJeton(?string $jeton): ?AppareilPointage
    {
        if ($jeton === null || $jeton === '' || strlen($jeton) > 100) {
            return null;
        }

        return $this->appareils->actifPourEmpreinte(self::empreinte($jeton));
    }

    /** Désactive le ou les téléphones de l'agent ; renvoie le nombre de téléphones désactivés. */
    public function revoquer(Agent $agent, ?User $admin): int
    {
        $actifs = $this->appareils->actifsPourAgent($agent);
        foreach ($actifs as $appareil) {
            $appareil->revoquer($admin);
        }
        foreach ($this->codes->enAttentePourAgent($agent) as $code) {
            $code->annuler();
        }
        $this->em->flush();

        return count($actifs);
    }
}
