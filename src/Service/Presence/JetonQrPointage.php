<?php

declare(strict_types=1);

namespace App\Service\Presence;

use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Jeton du QR affiché par la borne, renouvelé toutes les 30 secondes.
 *
 * Forme : « type.créneau.signature » où créneau = horodatage Unix ÷ 30 et
 * signature = HMAC-SHA256 tronqué, calculé avec une clé dérivée de APP_SECRET.
 * Rien n'est stocké : la borne et le serveur recalculent le même jeton.
 *
 * Un jeton est accepté pendant son créneau et le suivant (30 à 60 s), le temps
 * que l'agent vise l'écran et que la page s'ouvre. Une photo envoyée à un collègue
 * absent est donc périmée en moins d'une minute.
 */
class JetonQrPointage
{
    public const DUREE_SECONDES = 30;

    /** Arrivée ; « D » est réservé au futur scan de départ. */
    public const TYPE_ARRIVEE = 'A';
    public const TYPES = [self::TYPE_ARRIVEE];

    private readonly string $cle;

    public function __construct(
        private readonly ClockInterface $horloge,
        #[Autowire(param: 'kernel.secret')]
        string $secretApplication,
    ) {
        // Clé propre à cet usage : un jeton QR ne peut servir à rien d'autre dans l'application.
        $this->cle = hash_hmac('sha256', 'dispro-presence-qr-v1', $secretApplication, true);
    }

    private function signature(string $type, int $creneau): string
    {
        $brute = hash_hmac('sha256', $type . '|' . $creneau, $this->cle, true);

        return substr(rtrim(strtr(base64_encode($brute), '+/', '-_'), '='), 0, 22);
    }

    /**
     * @return array{jeton: string, expireDans: int} expireDans : secondes avant le prochain QR
     */
    public function generer(string $type = self::TYPE_ARRIVEE): array
    {
        $horodatage = $this->horloge->now()->getTimestamp();
        $creneau    = intdiv($horodatage, self::DUREE_SECONDES);

        return [
            'jeton'      => $type . '.' . $creneau . '.' . $this->signature($type, $creneau),
            'expireDans' => self::DUREE_SECONDES - ($horodatage % self::DUREE_SECONDES),
        ];
    }

    /** Type du jeton s'il est authentique et encore valable, sinon null. */
    public function verifier(string $jeton): ?string
    {
        if (strlen($jeton) > 64 || !preg_match('/^([A-Z])\.(\d{1,12})\.([A-Za-z0-9_-]{22})$/', $jeton, $m)) {
            return null;
        }

        [, $type, $creneau, $signature] = $m;
        $creneau = (int) $creneau;
        $actuel  = intdiv($this->horloge->now()->getTimestamp(), self::DUREE_SECONDES);

        if (!in_array($type, self::TYPES, true) || ($creneau !== $actuel && $creneau !== $actuel - 1)) {
            return null;
        }

        return hash_equals($this->signature($type, $creneau), $signature) ? $type : null;
    }
}
