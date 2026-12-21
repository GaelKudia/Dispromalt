<?php

namespace App\Tests\Integration\Service;

use App\Entity\Agent;
use App\Entity\AppareilPointage;
use App\Exception\PresenceException;
use App\Repository\AppareilPointageRepository;
use App\Repository\CodeActivationRepository;
use App\Service\Presence\ActivationTelephone;
use App\Tests\Integration\OutilsBaseDeDonnees;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Activation des téléphones sur une vraie base : usage unique, expiration,
 * un téléphone par agent, un agent par téléphone.
 */
class ActivationTelephoneDbTest extends KernelTestCase
{
    use OutilsBaseDeDonnees;

    private MockClock $horloge;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->preparerBase();
        $this->horloge = new MockClock('2026-12-15 09:00:00');
    }

    private function service(): ActivationTelephone
    {
        $c = static::getContainer();

        return new ActivationTelephone($this->em(), $c->get(AppareilPointageRepository::class), $c->get(CodeActivationRepository::class), $this->horloge);
    }

    private function agent(string $matricule, string $mode = Agent::MODE_SMARTPHONE): Agent
    {
        $agent = (new Agent('AGENT ' . $matricule, $matricule))->setModePointage($mode);
        $this->em()->persist($agent);
        $this->em()->flush();

        return $agent;
    }

    /** @return AppareilPointage[] */
    private function telephonesActifs(): array
    {
        return $this->em()->getRepository(AppareilPointage::class)->findBy(['revoqueLe' => null]);
    }

    public function testActivationComplete(): void
    {
        $agent = $this->agent('001');
        $admin = $this->creerUtilisateur('admin@test.local', ['ROLE_ADMIN']);

        $code     = $this->service()->genererCode($agent, $admin)['code'];
        $resultat = $this->service()->activer($code, null, 'Mozilla/5.0 test');

        self::assertSame($agent, $resultat['agent']);
        $appareil = $this->service()->appareilPourJeton($resultat['jeton']);
        self::assertNotNull($appareil);
        self::assertSame('001', $appareil->getAgent()->getMatricule());
        self::assertSame($admin, $appareil->getActivePar());
        self::assertNotSame($resultat['jeton'], $appareil->getEmpreinteJeton(), 'Le jeton en clair n\'est jamais stocké');
    }

    public function testCodeAUsageUnique(): void
    {
        $code = $this->service()->genererCode($this->agent('001'), null)['code'];
        $this->service()->activer($code, null, null);

        $this->expectException(PresenceException::class);
        $this->service()->activer($code, null, null);
    }

    public function testCodeExpireApresDixMinutes(): void
    {
        $code = $this->service()->genererCode($this->agent('001'), null)['code'];
        self::assertNotNull($this->service()->codeUtilisable($code));

        $this->horloge->sleep(10 * 60);

        self::assertNull($this->service()->codeUtilisable($code));
        $this->expectException(PresenceException::class);
        $this->service()->activer($code, null, null);
    }

    public function testUnNouveauCodeAnnuleLePrecedent(): void
    {
        $agent  = $this->agent('001');
        $ancien = $this->service()->genererCode($agent, null)['code'];
        $this->service()->genererCode($agent, null);

        self::assertNull($this->service()->codeUtilisable($ancien));
    }

    public function testCodeInconnuRefuse(): void
    {
        $this->expectException(PresenceException::class);
        $this->service()->activer('code-qui-n-existe-pas-du-tout', null, null);
    }

    public function testReactiverRemplaceLAncienTelephone(): void
    {
        $agent   = $this->agent('001');
        $premier = $this->service()->activer($this->service()->genererCode($agent, null)['code'], null, null)['jeton'];
        $second  = $this->service()->activer($this->service()->genererCode($agent, null)['code'], null, null)['jeton'];

        self::assertNull($this->service()->appareilPourJeton($premier), 'L\'ancien téléphone ne peut plus pointer');
        self::assertNotNull($this->service()->appareilPourJeton($second));
        self::assertCount(1, $this->telephonesActifs());
    }

    public function testUnTelephoneDejaLieNePeutPasPointerPourUnAutreAgent(): void
    {
        $jetonA = $this->service()->activer($this->service()->genererCode($this->agent('A1'), null)['code'], null, null)['jeton'];
        $codeB  = $this->service()->genererCode($this->agent('B1'), null)['code'];

        try {
            $this->service()->activer($codeB, $jetonA, null);
            self::fail('Activation refusée attendue');
        } catch (PresenceException $e) {
            self::assertStringContainsString('AGENT A1', $e->getMessage());
        }

        self::assertNotNull($this->service()->codeUtilisable($codeB), 'Le code de B n\'est pas consommé par l\'échec');
        self::assertTrue($this->em()->isOpen(), 'Une erreur métier ne ferme pas l\'EntityManager');
    }

    public function testLeMemeTelephonePeutEtreReactivePourLeMemeAgent(): void
    {
        $agent = $this->agent('001');
        $jeton = $this->service()->activer($this->service()->genererCode($agent, null)['code'], null, null)['jeton'];

        $nouveau = $this->service()->activer($this->service()->genererCode($agent, null)['code'], $jeton, null);

        self::assertSame($agent, $nouveau['agent']);
    }

    public function testAgentSansSmartphoneOuDesactiveRefuse(): void
    {
        $guerite = $this->agent('G1', Agent::MODE_GUERITE);
        try {
            $this->service()->genererCode($guerite, null);
            self::fail('Refus attendu pour un agent pointé par la guérite');
        } catch (PresenceException) {
        }

        $parti = $this->agent('P1')->setActif(false);
        $this->expectException(PresenceException::class);
        $this->service()->genererCode($parti, null);
    }

    public function testRevoquerCoupeLeTelephoneEtLesCodesEnAttente(): void
    {
        $agent = $this->agent('001');
        $jeton = $this->service()->activer($this->service()->genererCode($agent, null)['code'], null, null)['jeton'];
        $code  = $this->service()->genererCode($agent, null)['code'];

        self::assertSame(1, $this->service()->revoquer($agent, null));
        self::assertNull($this->service()->appareilPourJeton($jeton));
        self::assertNull($this->service()->codeUtilisable($code));
    }

    public function testJetonVideOuAberrantIgnore(): void
    {
        self::assertNull($this->service()->appareilPourJeton(null));
        self::assertNull($this->service()->appareilPourJeton(''));
        self::assertNull($this->service()->appareilPourJeton(str_repeat('x', 500)));
    }
}
