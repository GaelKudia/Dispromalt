<?php

namespace App\Tests\Integration\Service;

use App\Entity\Agent;
use App\Entity\ModificationPointage;
use App\Entity\Pointage;
use App\Exception\PresenceException;
use App\Repository\AgentRepository;
use App\Repository\JourCalendrierRepository;
use App\Repository\PointageRepository;
use App\Service\Presence\CalendrierPresence;
use App\Service\Presence\CorrectionPointage;
use App\Service\Presence\HorairePointage;
use App\Service\Presence\ValidationPresence;
use App\Repository\ValidationPeriodeRepository;
use App\Service\NotificationService;
use App\Tests\Integration\OutilsBaseDeDonnees;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Corrections du comptable dans la grille (mardi 15/12/2026, 10:00 à Kinshasa).
 */
class CorrectionPointageDbTest extends KernelTestCase
{
    use OutilsBaseDeDonnees;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->preparerBase();
    }

    private function correction(): CorrectionPointage
    {
        $c = static::getContainer();
        $calendrier = new CalendrierPresence($c->get(JourCalendrierRepository::class));
        $horloge = new MockClock(new \DateTimeImmutable('2026-12-15 10:00:00', new \DateTimeZone('Africa/Kinshasa')));
        $horaire = new HorairePointage($horloge, $calendrier, 'Africa/Kinshasa', '06:00', '07:46', '08:00');
        $validation = new ValidationPresence($this->em(), $c->get(ValidationPeriodeRepository::class), $calendrier, $horaire, $c->get(NotificationService::class), $horloge);

        return new CorrectionPointage($this->em(), $c->get(PointageRepository::class), $c->get(AgentRepository::class), $calendrier, $horaire, $validation);
    }

    private function agent(string $nom = 'AGENT', string $depuis = '2026-11-01'): Agent
    {
        $agent = new Agent($nom, $nom);
        (new \ReflectionProperty(Agent::class, 'createdAt'))->setValue($agent, new \DateTimeImmutable($depuis));
        $this->em()->persist($agent);
        $this->em()->flush();

        return $agent;
    }

    /** @return ModificationPointage[] */
    private function journal(): array
    {
        return $this->em()->getRepository(ModificationPointage::class)->findBy([], ['id' => 'ASC']);
    }

    public function testSaisieManuelleJournalisee(): void
    {
        $agent = $this->agent();
        $comptable = $this->creerUtilisateur('gestion@test.local', ['ROLE_GESTION_PRESENCE']);

        $p = $this->correction()->definir($agent, new \DateTimeImmutable('2026-12-14'), 'E', $comptable);

        self::assertSame(Pointage::SOURCE_MANUEL, $p->getSource());
        self::assertSame($comptable, $p->getSaisiPar());
        $j = $this->journal();
        self::assertCount(1, $j);
        self::assertNull($j[0]->getAncienStatut());
        self::assertSame('E', $j[0]->getNouveauStatut());
    }

    public function testCorrigerUnScanGardeLHeureEtLOrigine(): void
    {
        $agent = $this->agent();
        $heure = new \DateTimeImmutable('2026-12-14 07:50:00', new \DateTimeZone('Africa/Kinshasa'));
        $this->em()->persist((new Pointage($agent, $heure, 'R', Pointage::SOURCE_QR))->setHeureArrivee($heure));
        $this->em()->flush();

        $p = $this->correction()->definir($agent, new \DateTimeImmutable('2026-12-14'), 'P', null);

        self::assertSame('P', $p->getStatut());
        self::assertSame(Pointage::SOURCE_QR, $p->getSource());
        self::assertSame('07:50', $p->getHeureArrivee()->format('H:i'));
        self::assertSame('R', $this->journal()[0]->getAncienStatut());
    }

    public function testViderUneCaseSupprimeLePointageEtLeJournalise(): void
    {
        $agent = $this->agent();
        $this->correction()->definir($agent, new \DateTimeImmutable('2026-12-14'), 'C', null);

        self::assertNull($this->correction()->definir($agent, new \DateTimeImmutable('2026-12-14'), null, null));

        self::assertCount(0, $this->em()->getRepository(Pointage::class)->findAll());
        self::assertSame(['C', null], [$this->journal()[1]->getAncienStatut(), $this->journal()[1]->getNouveauStatut()]);
    }

    public function testMemeStatutSansEffet(): void
    {
        $agent = $this->agent();
        $this->correction()->definir($agent, new \DateTimeImmutable('2026-12-14'), 'P', null);
        $this->correction()->definir($agent, new \DateTimeImmutable('2026-12-14'), 'P', null);

        self::assertCount(1, $this->journal());
    }

    public function testJourAVenirSeulementExcuseCongeOuMalade(): void
    {
        $agent = $this->agent();
        self::assertSame('C', $this->correction()->definir($agent, new \DateTimeImmutable('2026-12-21'), 'C', null)->getStatut());

        $this->expectException(PresenceException::class);
        $this->correction()->definir($agent, new \DateTimeImmutable('2026-12-21'), 'P', null);
    }

    public function testJourNonOuvrableOuStatutInconnuRefuse(): void
    {
        $agent = $this->agent();
        foreach ([['2026-12-19', 'P'], ['2026-12-14', 'X']] as [$date, $statut]) {
            try {
                $this->correction()->definir($agent, new \DateTimeImmutable($date), $statut, null);
                self::fail('Refus attendu');
            } catch (PresenceException) {
            }
        }
        self::assertCount(0, $this->journal());
    }

    public function testTousPresentsNeToucheQueLesAgentsSansPointage(): void
    {
        $a = $this->agent('A');
        $b = $this->agent('B');
        $this->agent('NOUVEAU', '2026-12-20');
        $inactif = $this->agent('INACTIF')->setActif(false);
        $this->em()->flush();
        $this->correction()->definir($b, new \DateTimeImmutable('2026-12-14'), 'M', null);

        $n = $this->correction()->marquerPresents(new \DateTimeImmutable('2026-12-14'), null);

        self::assertSame(1, $n, 'Seul A : B est malade, NOUVEAU pas encore suivi, INACTIF exclu');
        $statuts = [];
        foreach ($this->em()->getRepository(Pointage::class)->findAll() as $p) {
            $statuts[$p->getAgent()->getNom()] = $p->getStatut();
        }
        ksort($statuts);
        self::assertSame(['A' => 'P', 'B' => 'M'], $statuts, 'Ni NOUVEAU ni INACTIF');
    }

    public function testTousPresentsRefusePourUnJourAVenir(): void
    {
        $this->expectException(PresenceException::class);
        $this->correction()->marquerPresents(new \DateTimeImmutable('2026-12-16'), null);
    }
}
