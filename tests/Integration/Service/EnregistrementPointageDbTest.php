<?php

namespace App\Tests\Integration\Service;

use App\Entity\Agent;
use App\Entity\JourCalendrier;
use App\Entity\Pointage;
use App\Exception\PresenceException;
use App\Repository\JourCalendrierRepository;
use App\Repository\PointageRepository;
use App\Service\Presence\CalendrierPresence;
use App\Service\Presence\EnregistrementPointage;
use App\Service\Presence\HorairePointage;
use App\Tests\Integration\OutilsBaseDeDonnees;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Enregistrement des arrivées sur une vraie base, à heure simulée (Kinshasa).
 */
class EnregistrementPointageDbTest extends KernelTestCase
{
    use OutilsBaseDeDonnees;

    private MockClock $horloge;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->preparerBase();
    }

    /** @param string $heure heure de Kinshasa, mardi 15/12/2026 sauf date précisée */
    private function service(string $heure, string $date = '2026-12-15'): EnregistrementPointage
    {
        $this->horloge = new MockClock(new \DateTimeImmutable("$date $heure", new \DateTimeZone('Africa/Kinshasa')));
        $c = static::getContainer();
        $horaire = new HorairePointage($this->horloge, new CalendrierPresence($c->get(JourCalendrierRepository::class)), 'Africa/Kinshasa', '06:00', '07:46', '08:00');

        return new EnregistrementPointage($this->em(), $c->get(PointageRepository::class), $horaire);
    }

    private function agent(string $matricule = '001'): Agent
    {
        $agent = new Agent('AGENT ' . $matricule, $matricule);
        $this->em()->persist($agent);
        $this->em()->flush();

        return $agent;
    }

    public function testArriveeALHeureEstPresente(): void
    {
        $r = $this->service('07:45:59')->arrivee($this->agent(), Pointage::SOURCE_QR);

        self::assertTrue($r['nouveau']);
        self::assertSame(Pointage::PRESENT, $r['pointage']->getStatut());

        $this->em()->clear();
        $relu = $this->em()->getRepository(Pointage::class)->findAll()[0];
        self::assertSame('2026-12-15', $relu->getJour()->format('Y-m-d'));
        self::assertSame('07:45', $relu->getHeureArrivee()->format('H:i'), 'Heure de Kinshasa conservée en base');
    }

    public function testArriveeEntre746Et800EstEnRetard(): void
    {
        $r = $this->service('08:00:30')->arrivee($this->agent(), Pointage::SOURCE_GUERITE);

        self::assertSame(Pointage::RETARD, $r['pointage']->getStatut());
    }

    public function testSecondScanNeModifiePasLePremier(): void
    {
        $agent = $this->agent();
        $this->service('07:10:00')->arrivee($agent, Pointage::SOURCE_QR);

        $r = $this->service('07:55:00')->arrivee($agent, Pointage::SOURCE_QR);

        self::assertFalse($r['nouveau']);
        self::assertSame(Pointage::PRESENT, $r['pointage']->getStatut());
        self::assertCount(1, $this->em()->getRepository(Pointage::class)->findAll());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function horsFenetre(): iterable
    {
        yield 'avant 06:00'      => ['05:59:00', '2026-12-15', 'ouvre à 06:00'];
        yield 'après 08:00'      => ['08:01:00', '2026-12-15', 'fermé depuis 08:00'];
        yield 'samedi'           => ['07:00:00', '2026-12-19', 'non ouvrable'];
        yield 'Noël'             => ['07:00:00', '2026-12-25', 'non ouvrable'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('horsFenetre')]
    public function testRefusHorsFenetre(string $heure, string $date, string $message): void
    {
        $agent = $this->agent();

        try {
            $this->service($heure, $date)->arrivee($agent, Pointage::SOURCE_QR);
            self::fail('Refus attendu');
        } catch (PresenceException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
        self::assertCount(0, $this->em()->getRepository(Pointage::class)->findAll());
    }

    public function testJourChomeParLeComptableRefuse(): void
    {
        $this->em()->persist(new JourCalendrier(new \DateTimeImmutable('2026-12-15'), false, 'Journée chômée'));
        $this->em()->flush();

        $this->expectException(PresenceException::class);
        $this->service('07:00:00')->arrivee($this->agent(), Pointage::SOURCE_QR);
    }

    public function testAgentDesactiveRefuse(): void
    {
        $agent = $this->agent()->setActif(false);

        $this->expectException(PresenceException::class);
        $this->service('07:00:00')->arrivee($agent, Pointage::SOURCE_GUERITE);
    }

    public function testLaGueriteAnnuleSaPropreSaisiePendantLaFenetre(): void
    {
        $garde = $this->creerUtilisateur('garde@test.local', ['ROLE_GUERITE']);
        $p = $this->service('07:00:00')->arrivee($this->agent(), Pointage::SOURCE_GUERITE, $garde)['pointage'];

        $this->service('07:05:00')->annulerSaisieGuerite($p, $garde);

        self::assertCount(0, $this->em()->getRepository(Pointage::class)->findAll());
    }

    public function testLaGueriteNePeutPasAnnulerApresLaFermetureNiLaSaisieDUnAutre(): void
    {
        $garde = $this->creerUtilisateur('garde@test.local', ['ROLE_GUERITE']);
        $autre = $this->creerUtilisateur('autre@test.local', ['ROLE_GUERITE']);
        $p = $this->service('07:00:00')->arrivee($this->agent(), Pointage::SOURCE_GUERITE, $garde)['pointage'];

        foreach ([['08:30:00', $garde], ['07:10:00', $autre]] as [$heure, $utilisateur]) {
            try {
                $this->service($heure)->annulerSaisieGuerite($p, $utilisateur);
                self::fail('Annulation refusée attendue');
            } catch (PresenceException) {
            }
        }
        self::assertCount(1, $this->em()->getRepository(Pointage::class)->findAll());
    }
}
