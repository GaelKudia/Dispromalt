<?php

declare(strict_types=1);

namespace App\Service\Presence;

use App\Entity\User;
use App\Entity\ValidationPeriode;
use App\Exception\PresenceException;
use App\Repository\ValidationPeriodeRepository;
use App\Service\NotificationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Validation des périodes de paie par le coordonnateur, et verrouillage qui en découle.
 *
 *  - le comptable soumet une période terminée (après le 25) ;
 *  - le coordonnateur la valide, ou la renvoie avec un motif ;
 *  - soumise ou validée, la période est verrouillée : ni la grille ni le calendrier
 *    de ses jours ne peuvent plus être modifiés ;
 *  - un administrateur peut rouvrir une période validée (erreur découverte après coup).
 */
class ValidationPresence
{
    private const URL_GRILLE = '/presences/grille?mois=%d&annee=%d';
    private const MOIS = ['', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ValidationPeriodeRepository $validations,
        private readonly CalendrierPresence $calendrier,
        private readonly HorairePointage $horaire,
        private readonly NotificationService $notifications,
        private readonly ClockInterface $horloge,
    ) {
    }

    public function pour(int $mois, int $annee): ?ValidationPeriode
    {
        return $this->validations->pour($mois, $annee);
    }

    public static function libellePeriode(int $mois, int $annee): string
    {
        return self::MOIS[$mois] . ' ' . $annee;
    }

    /** La période contenant ce jour est-elle verrouillée ? */
    public function estVerrouille(\DateTimeImmutable $jour): bool
    {
        $p = $this->calendrier->periodeContenant($jour);

        return $this->validations->pour($p['mois'], $p['annee'])?->isVerrouillee() ?? false;
    }

    /** Refuse toute modification d'un jour appartenant à une période soumise ou validée. */
    public function verifierModifiable(\DateTimeImmutable $jour): void
    {
        if ($this->estVerrouille($jour)) {
            $p = $this->calendrier->periodeContenant($jour);
            throw new PresenceException(sprintf(
                'La période de %s est soumise ou validée par le coordonnateur : elle ne peut plus être modifiée.',
                self::libellePeriode($p['mois'], $p['annee'])
            ));
        }
    }

    /** La période est-elle terminée (on est après son 25) ? */
    public function estTerminee(int $mois, int $annee): bool
    {
        return $this->horaire->aujourdhui()->format('Y-m-d') > $this->calendrier->periode($mois, $annee)['fin']->format('Y-m-d');
    }

    public function soumettre(int $mois, int $annee, ?User $comptable): ValidationPeriode
    {
        if (!$this->estTerminee($mois, $annee)) {
            throw new PresenceException(sprintf('La période ne peut être soumise qu\'une fois terminée, après le %s.', $this->calendrier->periode($mois, $annee)['fin']->format('d/m/Y')));
        }

        $validation = $this->validations->pour($mois, $annee);
        if ($validation?->isVerrouillee()) {
            throw new PresenceException('Cette période est déjà soumise ou validée.');
        }
        if ($validation === null) {
            $validation = new ValidationPeriode($mois, $annee);
            $this->em->persist($validation);
        }
        $validation->soumettre($comptable, $this->maintenant());
        $this->em->flush();

        $this->notifications->notifyRoles(
            ['ROLE_COORDON'],
            '🗓️ Présences à valider',
            sprintf('Les présences de %s sont prêtes : vérifiez-les puis validez la période.', self::libellePeriode($mois, $annee)),
            'info',
            sprintf(self::URL_GRILLE, $mois, $annee),
            true,
            $comptable
        );

        return $validation;
    }

    public function valider(int $mois, int $annee, ?User $coordonnateur): ValidationPeriode
    {
        $validation = $this->attendreSoumise($mois, $annee);
        $validation->decider(ValidationPeriode::VALIDEE, $coordonnateur, $this->maintenant());
        $this->em->flush();

        $this->prevenirComptables($validation, '✅ Présences validées', sprintf(
            'Le coordonnateur a validé les présences de %s. La période est verrouillée.',
            self::libellePeriode($mois, $annee)
        ), 'success', $coordonnateur);

        return $validation;
    }

    public function renvoyer(int $mois, int $annee, ?User $coordonnateur, string $motif): ValidationPeriode
    {
        $motif = trim($motif);
        if ($motif === '') {
            throw new PresenceException('Indiquez au comptable ce qu\'il doit corriger.');
        }

        $validation = $this->attendreSoumise($mois, $annee);
        $validation->decider(ValidationPeriode::RENVOYEE, $coordonnateur, $this->maintenant(), mb_substr($motif, 0, 500));
        $this->em->flush();

        $this->prevenirComptables($validation, '↩️ Présences à corriger', sprintf(
            'Le coordonnateur renvoie les présences de %s : %s',
            self::libellePeriode($mois, $annee),
            $validation->getMotif()
        ), 'warning', $coordonnateur);

        return $validation;
    }

    public function rouvrir(int $mois, int $annee, ?User $admin, string $motif): ValidationPeriode
    {
        $validation = $this->validations->pour($mois, $annee);
        if ($validation === null || $validation->getStatut() !== ValidationPeriode::VALIDEE) {
            throw new PresenceException('Seule une période validée peut être rouverte.');
        }
        $motif = trim($motif);
        if ($motif === '') {
            throw new PresenceException('Indiquez pourquoi la période est rouverte.');
        }

        $validation->decider(ValidationPeriode::ROUVERTE, $admin, $this->maintenant(), mb_substr($motif, 0, 500));
        $this->em->flush();

        $this->prevenirComptables($validation, '🔓 Période rouverte', sprintf(
            'Les présences de %s ont été rouvertes par l\'administrateur : %s',
            self::libellePeriode($mois, $annee),
            $validation->getMotif()
        ), 'warning', $admin);

        return $validation;
    }

    private function attendreSoumise(int $mois, int $annee): ValidationPeriode
    {
        $validation = $this->validations->pour($mois, $annee);
        if ($validation === null || $validation->getStatut() !== ValidationPeriode::SOUMISE) {
            throw new PresenceException('Cette période n\'est pas en attente de validation.');
        }

        return $validation;
    }

    private function prevenirComptables(ValidationPeriode $v, string $titre, string $message, string $type, ?User $auteur): void
    {
        $destinataires = $this->notifications->findUsersWithRoles(['ROLE_GESTION_PRESENCE']);
        if ($v->getSoumisePar() !== null && !in_array($v->getSoumisePar(), $destinataires, true)) {
            $destinataires[] = $v->getSoumisePar();
        }

        $this->notifications->notifyUsers($destinataires, $titre, $message, $type, sprintf(self::URL_GRILLE, $v->getMois(), $v->getAnnee()), true, $auteur);
    }

    private function maintenant(): \DateTimeImmutable
    {
        return $this->horloge->now()->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }
}
