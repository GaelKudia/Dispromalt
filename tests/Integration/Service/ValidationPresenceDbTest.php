<?php

namespace App\Tests\Integration\Service;

use App\Entity\Agent;
use App\Entity\Notification;
use App\Entity\User;
use App\Entity\ValidationPeriode;
use App\Exception\PresenceException;
use App\Repository\AgentRepository;
use App\Repository\JourCalendrierRepository;
use App\Repository\PointageRepository;
use App\Repository\ValidationPeriodeRepository;
use App\Service\NotificationService;
use App\Service\Presence\CalendrierPresence;
use App\Service\Presence\CorrectionPointage;
use App\Service\Presence\HorairePointage;
use App\Service\Presence\ValidationPresence;
use App\Tests\Integration\OutilsBaseDeDonnees;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Circuit de validation de la période de décembre 2026 (26/11 → 25/12) et verrouillage.
 */
class ValidationPresenceDbTest extends KernelTestCase
{
    use OutilsBaseDeDonnees;

    private MockClock $horloge;
    private User $comptable;
    private User $coordon;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->preparerBase();
        $this->horloge = new MockClock(new \DateTimeImmutable('2026-12-28 09:00:00', new \DateTimeZone('Africa/Kinshasa')));
        $this->comptable = $this->creerUtilisateur('gestion@test.local', ['ROLE_COMPTA', 'ROLE_GESTION_PRESENCE']);
        $this->coordon = $this->creerUtilisateur('coordon@test.local', ['ROLE_COORDON']);
    }

    /** @return array{0: ValidationPresence, 1: CorrectionPointage} */
    private function services(): array
    {
        $c = static::getContainer();
        $calendrier = new CalendrierPresence($c->get(JourCalendrierRepository::class));
        $horaire = new HorairePointage($this->horloge, $calendrier, 'Africa/Kinshasa', '06:00', '07:46', '08:00');
        $validation = new ValidationPresence($this->em(), $c->get(ValidationPeriodeRepository::class), $calendrier, $horaire, $c->get(NotificationService::class), $this->horloge);

        return [$validation, new CorrectionPointage($this->em(), $c->get(PointageRepository::class), $c->get(AgentRepository::class), $calendrier, $horaire, $validation)];
    }

    /** @return string[] titres des notifications reçues */
    private function notifications(User $user): array
    {
        return array_map(static fn (Notification $n) => $n->getTitle(), $this->em()->getRepository(Notification::class)->findBy(['user' => $user]));
    }

    private function agent(): Agent
    {
        $agent = new Agent('AGENT', '001');
        (new \ReflectionProperty(Agent::class, 'createdAt'))->setValue($agent, new \DateTimeImmutable('2026-11-01'));
        $this->em()->persist($agent);
        $this->em()->flush();

        return $agent;
    }

    public function testSoumissionImpossibleAvantLaFinDeLaPeriode(): void
    {
        $this->horloge->modify('2026-12-25 18:00:00');
        [$validation] = $this->services();

        $this->expectException(PresenceException::class);
        $validation->soumettre(12, 2026, $this->comptable);
    }

    public function testSoumettreVerrouilleEtPrevientLeCoordonnateur(): void
    {
        $agent = $this->agent();
        [$validation, $correction] = $this->services();

        $validation->soumettre(12, 2026, $this->comptable);

        self::assertContains('🗓️ Présences à valider', $this->notifications($this->coordon));
        self::assertTrue($validation->estVerrouille(new \DateTimeImmutable('2026-12-01')));
        self::assertFalse($validation->estVerrouille(new \DateTimeImmutable('2026-12-26')), 'La période suivante reste ouverte');

        foreach (['definir' => fn () => $correction->definir($agent, new \DateTimeImmutable('2026-12-14'), 'E', $this->comptable),
                  'tous'    => fn () => $correction->marquerPresents(new \DateTimeImmutable('2026-12-14'), $this->comptable)] as $nom => $action) {
            try {
                $action();
                self::fail("$nom : refus attendu sur une période soumise");
            } catch (PresenceException $e) {
                self::assertStringContainsString('décembre 2026', $e->getMessage());
            }
        }
    }

    public function testRenvoiAvecMotifDeverrouilleEtPrevientLeComptable(): void
    {
        $agent = $this->agent();
        [$validation, $correction] = $this->services();
        $validation->soumettre(12, 2026, $this->comptable);

        try {
            $validation->renvoyer(12, 2026, $this->coordon, '   ');
            self::fail('Motif obligatoire');
        } catch (PresenceException) {
        }

        $v = $validation->renvoyer(12, 2026, $this->coordon, 'Revoir le 14/12');

        self::assertSame(ValidationPeriode::RENVOYEE, $v->getStatut());
        self::assertSame('Revoir le 14/12', $v->getMotif());
        self::assertContains('↩️ Présences à corriger', $this->notifications($this->comptable));
        self::assertNotNull($correction->definir($agent, new \DateTimeImmutable('2026-12-14'), 'E', $this->comptable), 'De nouveau modifiable');

        $validation->soumettre(12, 2026, $this->comptable);
        self::assertSame(ValidationPeriode::SOUMISE, $validation->pour(12, 2026)->getStatut());
        self::assertNull($validation->pour(12, 2026)->getMotif(), 'Le motif du renvoi est effacé à la nouvelle soumission');
    }

    public function testValidationDefinitiveEtReouvertureParLAdmin(): void
    {
        [$validation] = $this->services();
        $admin = $this->creerUtilisateur('admin@test.local', ['ROLE_ADMIN']);

        try {
            $validation->valider(12, 2026, $this->coordon);
            self::fail('Rien à valider tant que la période n\'est pas soumise');
        } catch (PresenceException) {
        }

        $validation->soumettre(12, 2026, $this->comptable);
        $v = $validation->valider(12, 2026, $this->coordon);

        self::assertSame(ValidationPeriode::VALIDEE, $v->getStatut());
        self::assertSame($this->coordon, $v->getDecisionPar());
        self::assertContains('✅ Présences validées', $this->notifications($this->comptable));
        self::assertTrue($validation->estVerrouille(new \DateTimeImmutable('2026-12-01')));

        try {
            $validation->soumettre(12, 2026, $this->comptable);
            self::fail('Déjà validée');
        } catch (PresenceException) {
        }

        $validation->rouvrir(12, 2026, $admin, 'Erreur sur un congé');
        self::assertFalse($validation->estVerrouille(new \DateTimeImmutable('2026-12-01')));
        self::assertContains('🔓 Période rouverte', $this->notifications($this->comptable));
    }

    public function testOnNeRouvreQuUnePeriodeValideeAvecUnMotif(): void
    {
        [$validation] = $this->services();
        $validation->soumettre(12, 2026, $this->comptable);

        $this->expectException(PresenceException::class);
        $validation->rouvrir(12, 2026, null, 'motif');
    }
}
