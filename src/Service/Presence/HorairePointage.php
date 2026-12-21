<?php

declare(strict_types=1);

namespace App\Service\Presence;

use App\Entity\Pointage;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Règle horaire du pointage, toujours à l'heure du serveur dans le fuseau de la société
 * (Africa/Kinshasa par défaut), jamais à l'heure du téléphone.
 *
 * Avec les valeurs par défaut (config/services.yaml, paramètres presence.*) :
 *   avant 06:00          → pointage pas encore ouvert
 *   06:00 → 07:45        → Présent (P)
 *   07:46 → 08:00        → Retard (R), la minute 08:00 comprise
 *   à partir de 08:01    → pointage fermé ; sans pointage le jour compte Absent (A)
 *
 * L'absence n'est jamais écrite en base par une tâche planifiée :
 * elle se déduit (statutDuJour), ce qui évite tout cron en production.
 */
class HorairePointage
{
    public const FENETRE_NON_OUVRABLE = 'NON_OUVRABLE';
    public const FENETRE_PAS_OUVERTE  = 'PAS_OUVERTE';
    public const FENETRE_OUVERTE      = 'OUVERTE';
    public const FENETRE_FERMEE       = 'FERMEE';

    private readonly \DateTimeZone $fuseau;

    public function __construct(
        private readonly ClockInterface $horloge,
        private readonly CalendrierPresence $calendrier,
        #[Autowire(param: 'presence.fuseau')]
        string $fuseau,
        #[Autowire(param: 'presence.heure_ouverture')]
        private readonly string $heureOuverture,
        #[Autowire(param: 'presence.heure_debut_retard')]
        private readonly string $heureDebutRetard,
        #[Autowire(param: 'presence.heure_fermeture')]
        private readonly string $heureFermeture,
    ) {
        $this->fuseau = new \DateTimeZone($fuseau);

        foreach ([$heureOuverture, $heureDebutRetard, $heureFermeture] as $heure) {
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $heure)) {
                throw new \InvalidArgumentException(sprintf('Heure de pointage invalide : « %s » (format HH:MM attendu).', $heure));
            }
        }
        if (!($heureOuverture < $heureDebutRetard && $heureDebutRetard <= $heureFermeture)) {
            throw new \InvalidArgumentException('Heures de pointage incohérentes : ouverture < début du retard ≤ fermeture attendu.');
        }
    }

    public function getFuseau(): \DateTimeZone { return $this->fuseau; }
    public function getHeureOuverture(): string { return $this->heureOuverture; }
    public function getHeureDebutRetard(): string { return $this->heureDebutRetard; }
    public function getHeureFermeture(): string { return $this->heureFermeture; }

    /** Heure courante dans le fuseau de la société. */
    public function maintenant(): \DateTimeImmutable
    {
        return $this->horloge->now()->setTimezone($this->fuseau);
    }

    /** Date du jour (minuit) dans le fuseau de la société. */
    public function aujourdhui(): \DateTimeImmutable
    {
        return $this->maintenant()->setTime(0, 0);
    }

    /**
     * Statut obtenu par une arrivée à cette heure : P, R, ou null si le pointage n'est pas ouvert.
     * Ne regarde que l'horaire ; le calendrier est vérifié par etatFenetre().
     */
    public function statutPourArrivee(\DateTimeImmutable $heure): ?string
    {
        $hm = $heure->setTimezone($this->fuseau)->format('H:i');

        if ($hm < $this->heureOuverture || $hm > $this->heureFermeture) {
            return null;
        }

        return $hm < $this->heureDebutRetard ? Pointage::PRESENT : Pointage::RETARD;
    }

    /**
     * État de la fenêtre de pointage : ce que la borne doit afficher.
     */
    public function etatFenetre(?\DateTimeImmutable $instant = null): string
    {
        $instant = ($instant ?? $this->maintenant())->setTimezone($this->fuseau);

        if (!$this->calendrier->estOuvrable($instant->setTime(0, 0))) {
            return self::FENETRE_NON_OUVRABLE;
        }

        $hm = $instant->format('H:i');
        if ($hm < $this->heureOuverture) {
            return self::FENETRE_PAS_OUVERTE;
        }

        return $hm <= $this->heureFermeture ? self::FENETRE_OUVERTE : self::FENETRE_FERMEE;
    }

    /**
     * Statut à afficher pour un agent et un jour.
     *
     * - un pointage existe → son statut ;
     * - jour non ouvrable → null ;
     * - jour ouvrable passé, ou aujourd'hui après la fermeture, sans pointage → A ;
     * - sinon (futur, ou fenêtre pas encore fermée) → null : rien à afficher.
     *
     * @param bool|null $ouvrable si déjà connu (évite une requête par case de la grille)
     */
    public function statutDuJour(?Pointage $pointage, \DateTimeImmutable $jour, ?bool $ouvrable = null): ?string
    {
        if ($pointage !== null) {
            return $pointage->getStatut();
        }

        $ouvrable ??= $this->calendrier->estOuvrable($jour);
        if (!$ouvrable) {
            return null;
        }

        $maintenant = $this->maintenant();
        $cleJour    = $jour->format('Y-m-d');
        $cleAuj     = $maintenant->format('Y-m-d');

        if ($cleJour < $cleAuj) {
            return Pointage::ABSENT;
        }
        if ($cleJour === $cleAuj && $maintenant->format('H:i') > $this->heureFermeture) {
            return Pointage::ABSENT;
        }

        return null;
    }
}
