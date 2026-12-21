<?php

namespace App\Tests\Integration\Service;

use App\Entity\Agent;
use App\Entity\Pointage;
use App\Entity\Service;
use App\Repository\AgentRepository;
use App\Repository\JourCalendrierRepository;
use App\Repository\PointageRepository;
use App\Service\Presence\BilanPresence;
use App\Service\Presence\CalendrierPresence;
use App\Service\Presence\HorairePointage;
use App\Tests\Integration\OutilsBaseDeDonnees;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Bilans et retenues de la période de décembre 2026 (26/11 → 25/12, 21 jours ouvrables),
 * calculés le mardi 15/12/2026 à 10:00, heure de Kinshasa.
 */
class BilanPresenceDbTest extends KernelTestCase
{
    use OutilsBaseDeDonnees;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->preparerBase();
    }

    private function bilans(): BilanPresence
    {
        $c = static::getContainer();
        $horloge = new MockClock(new \DateTimeImmutable('2026-12-15 10:00:00', new \DateTimeZone('Africa/Kinshasa')));
        $calendrier = new CalendrierPresence($c->get(JourCalendrierRepository::class));
        $horaire = new HorairePointage($horloge, $calendrier, 'Africa/Kinshasa', '06:00', '07:46', '08:00');

        return new BilanPresence($calendrier, $horaire, $c->get(AgentRepository::class), $c->get(PointageRepository::class), 300, 3, 250);
    }

    /** Agent suivi depuis la date donnée (createdAt forcé). */
    private function agent(string $nom, string $depuis = '2026-11-01', ?string $salaire = null): Agent
    {
        $agent = (new Agent($nom, $nom))->setSalaireMensuel($salaire);
        (new \ReflectionProperty(Agent::class, 'createdAt'))->setValue($agent, new \DateTimeImmutable($depuis . ' 09:00:00'));
        $this->em()->persist($agent);
        $this->em()->flush();

        return $agent;
    }

    /** @param array<string, string> $statuts date => statut */
    private function pointer(Agent $agent, array $statuts): void
    {
        foreach ($statuts as $date => $statut) {
            $this->em()->persist(new Pointage($agent, new \DateTimeImmutable($date), $statut, Pointage::SOURCE_MANUEL));
        }
        $this->em()->flush();
    }

    /** @return array<string, mixed> */
    private function ligne(array $bilan, Agent $agent): array
    {
        foreach ($bilan['lignes'] as $l) {
            if ($l['agent']->getId() === $agent->getId()) {
                return $l;
            }
        }
        self::fail('Agent absent du bilan');
    }

    public function testTotauxRetenuesEtNetCommeLaMaquette(): void
    {
        $agent = $this->agent('KUDIA', '2026-11-01', '150');
        $this->pointer($agent, [
            '2026-11-26' => 'P', '2026-11-27' => 'R', '2026-11-30' => 'R', '2026-12-01' => 'R',
            '2026-12-02' => 'E', '2026-12-03' => 'C', '2026-12-04' => 'M',
        ]);

        $bilan = $this->bilans()->calculer(12, 2026);
        $l = $this->ligne($bilan, $agent);

        self::assertCount(21, $bilan['jours']);
        // 14 jours ouvrables jusqu'à aujourd'hui (fenêtre fermée à 10:00) : 7 pointés, 7 sans pointage → A
        self::assertSame(['P' => 1, 'R' => 3, 'A' => 7, 'E' => 1, 'C' => 1, 'M' => 1, 'N' => 7], $l['totaux']);
        self::assertTrue($l['cases']['2026-12-07']['deduit']);
        self::assertFalse($l['cases']['2026-11-26']['deduit']);
        self::assertNull($l['cases']['2026-12-16']['statut'], 'Jour à venir : vide');

        self::assertSame(1, $l['tranchesRetard']);
        self::assertSame(7 * 300, $l['retenueAbsencesCentimes']);
        self::assertSame(250, $l['retenueRetardsCentimes']);
        self::assertSame(2350, $l['retenueCentimes']);       // 23,50 $
        self::assertSame(15000, $l['salaireCentimes']);
        self::assertSame(12650, $l['netCentimes']);           // 126,50 $
        self::assertEqualsWithDelta(4 / 21 * 100, $l['taux'], 0.001);
    }

    public function testPasDAbsenceAvantLArriveeDeLAgent(): void
    {
        $nouveau = $this->agent('NOUVEAU', '2026-12-10');

        $l = $this->ligne($this->bilans()->calculer(12, 2026), $nouveau);

        self::assertNull($l['cases']['2026-12-09']['statut']);
        self::assertSame(4, $l['totaux']['A'], '10, 11, 14 et 15 décembre');
    }

    public function testLeNetNeDevientJamaisNegatif(): void
    {
        $agent = $this->agent('SANS SALAIRE');

        $l = $this->ligne($this->bilans()->calculer(12, 2026), $agent);

        self::assertGreaterThan(0, $l['retenueCentimes']);
        self::assertSame(0, $l['netCentimes']);
    }

    public function testAgentDesactiveVisibleSeulementSIlAPointeSurLaPeriode(): void
    {
        $parti = $this->agent('PARTI');
        $this->pointer($parti, ['2026-11-26' => 'P']);
        $parti->setActif(false);
        $ancien = $this->agent('ANCIEN');
        $ancien->setActif(false);
        $this->em()->flush();

        $noms = array_map(static fn ($l) => $l['agent']->getNom(), $this->bilans()->calculer(12, 2026)['lignes']);

        self::assertContains('PARTI', $noms);
        self::assertNotContains('ANCIEN', $noms);
    }

    public function testTotauxGenerauxEtParDepartement(): void
    {
        $compta = (new Service())->setNom('Comptabilité');
        $this->em()->persist($compta);
        $a = $this->agent('A', '2026-11-01', '100')->setService($compta);
        $b = $this->agent('B', '2026-11-01', '200');
        $this->em()->flush();
        $this->pointer($a, ['2026-11-26' => 'P']);

        $bilan = $this->bilans()->calculer(12, 2026);

        self::assertSame(30000, $bilan['total']['salaireCentimes']);
        self::assertSame($this->ligne($bilan, $a)['retenueCentimes'] + $this->ligne($bilan, $b)['retenueCentimes'], $bilan['total']['retenueCentimes']);
        self::assertSame(1, $bilan['parService']['Comptabilité']['agents']);
        self::assertSame(1, $bilan['parService']['Sans département']['agents']);
        self::assertSame(13, $bilan['parService']['Comptabilité']['A']);
    }
}
