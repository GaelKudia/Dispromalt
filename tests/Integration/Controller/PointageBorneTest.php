<?php

namespace App\Tests\Integration\Controller;

use App\Entity\Agent;
use App\Entity\AppareilPointage;
use App\Entity\Pointage;
use App\Service\Presence\ActivationTelephone;
use App\Service\Presence\JetonQrPointage;
use App\Tests\Integration\OutilsBaseDeDonnees;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Parcours HTTP du pointage : écran de la borne, scan par le téléphone, guérite.
 * L'heure est simulée (heure de Kinshasa, mardi 15/12/2026).
 */
class PointageBorneTest extends WebTestCase
{
    use OutilsBaseDeDonnees;
    use ClockSensitiveTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->preparerBase();
        $this->heure('07:40:00');
    }

    private function heure(string $heure, string $date = '2026-12-15'): void
    {
        self::mockTime(new \DateTimeImmutable("$date $heure", new \DateTimeZone('Africa/Kinshasa')));
    }

    private function agent(string $matricule = '001', string $mode = Agent::MODE_SMARTPHONE): Agent
    {
        $agent = (new Agent('AGENT ' . $matricule, $matricule))->setModePointage($mode);
        $this->em()->persist($agent);
        $this->em()->flush();

        return $agent;
    }

    /** Active un téléphone pour l'agent et pose son cookie dans le navigateur de test. */
    private function telephoneActive(Agent $agent): void
    {
        $activation = static::getContainer()->get(ActivationTelephone::class);
        $jeton = $activation->activer($activation->genererCode($agent, null)['code'], null, null)['jeton'];
        $this->client->getCookieJar()->set(new Cookie(ActivationTelephone::COOKIE, $jeton, null, ActivationTelephone::CHEMIN_COOKIE, 'localhost'));
    }

    private function lienDuQr(): string
    {
        return '/pointage/scan?t=' . static::getContainer()->get(JetonQrPointage::class)->generer()['jeton'];
    }

    /** @return Pointage[] */
    private function pointages(): array
    {
        $this->em()->clear();

        return $this->em()->getRepository(Pointage::class)->findAll();
    }

    // ── Borne ────────────────────────────────────────────────────────

    public function testLaBorneAfficheLeQrPendantLaFenetre(): void
    {
        $this->client->loginUser($this->creerUtilisateur('borne@test.local', ['ROLE_BORNE']));

        $this->client->request('GET', '/borne');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#qr[src^="data:image/svg+xml"]');

        $this->client->request('GET', '/borne/etat');
        $etat = json_decode($this->client->getResponse()->getContent(), true);
        self::assertSame('OUVERTE', $etat['etat']);
        self::assertNotNull($etat['qr']);
        self::assertSame('07:40:00', $etat['heure']);
    }

    public function testLaBorneMasqueLeQrApres8h(): void
    {
        $this->heure('08:01:00');
        $this->client->loginUser($this->creerUtilisateur('borne@test.local', ['ROLE_BORNE']));

        $this->client->request('GET', '/borne/etat');
        $etat = json_decode($this->client->getResponse()->getContent(), true);
        self::assertSame('FERMEE', $etat['etat']);
        self::assertNull($etat['qr']);
    }

    public function testLeCompteBorneEstRedirigeVersLEcranQr(): void
    {
        $this->client->loginUser($this->creerUtilisateur('borne@test.local', ['ROLE_BORNE']));

        $this->client->request('GET', '/dashboard');
        self::assertResponseRedirects('/borne');
    }

    public function testLaBorneEstInterditeAuxAutresRoles(): void
    {
        $this->client->loginUser($this->creerUtilisateur('compta@test.local', ['ROLE_COMPTA']));

        $this->client->request('GET', '/borne/etat');
        self::assertResponseStatusCodeSame(403);
    }

    // ── Scan par le téléphone ────────────────────────────────────────

    public function testScanALHeureEnregistreUnePresence(): void
    {
        $this->telephoneActive($this->agent());

        $this->client->request('GET', $this->lienDuQr());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Arrivée à 07:40');
        self::assertSelectorTextContains('body', 'Présent');
        $p = $this->pointages();
        self::assertCount(1, $p);
        self::assertSame(Pointage::SOURCE_QR, $p[0]->getSource());
        self::assertNotNull($this->em()->getRepository(AppareilPointage::class)->findAll()[0]->getDernierUsage());
    }

    public function testScanA750EnregistreUnRetard(): void
    {
        $this->heure('07:50:00');
        $this->telephoneActive($this->agent());

        $this->client->request('GET', $this->lienDuQr());

        self::assertSelectorTextContains('body', 'Retard');
        self::assertSame(Pointage::RETARD, $this->pointages()[0]->getStatut());
    }

    public function testSecondScanIndiqueDejaPointe(): void
    {
        $this->telephoneActive($this->agent());
        $this->client->request('GET', $this->lienDuQr());

        $this->heure('07:55:00');
        $this->client->request('GET', $this->lienDuQr());

        self::assertSelectorTextContains('body', 'déjà pointé');
        self::assertCount(1, $this->pointages());
        self::assertSame(Pointage::PRESENT, $this->pointages()[0]->getStatut());
    }

    public function testScanSansTelephoneActiveRefuse(): void
    {
        $this->agent();

        $this->client->request('GET', $this->lienDuQr());

        self::assertResponseStatusCodeSame(403);
        self::assertCount(0, $this->pointages());
    }

    public function testPhotoDuQrPerimeeRefusee(): void
    {
        $this->telephoneActive($this->agent());
        $lien = $this->lienDuQr();

        $this->heure('07:41:05'); // 65 s plus tard : la photo envoyée ne vaut plus rien
        $this->client->request('GET', $lien);

        self::assertResponseStatusCodeSame(400);
        self::assertCount(0, $this->pointages());
    }

    public function testScanApresLaFermetureRefuse(): void
    {
        $this->telephoneActive($this->agent());
        $this->heure('08:00:50'); // QR encore affiché (minute 08:00)
        $lien = $this->lienDuQr();

        $this->heure('08:01:10');
        $this->client->request('GET', $lien);

        self::assertResponseStatusCodeSame(409);
        self::assertSelectorTextContains('body', 'fermé');
        self::assertCount(0, $this->pointages());
    }

    // ── Guérite ──────────────────────────────────────────────────────

    public function testLaGueritePointeUnAgentSansSmartphone(): void
    {
        $agent = $this->agent('G1', Agent::MODE_GUERITE);
        $this->client->loginUser($this->creerUtilisateur('garde@test.local', ['ROLE_GUERITE']));

        $this->client->request('GET', '/guerite/pointage');
        self::assertSelectorTextContains('body', 'AGENT G1');
        $this->client->submitForm('Arrivé');
        self::assertResponseRedirects('/guerite/pointage');

        $p = $this->pointages();
        self::assertCount(1, $p);
        self::assertSame(Pointage::SOURCE_GUERITE, $p[0]->getSource());
        self::assertSame('garde@test.local', $p[0]->getSaisiPar()?->getEmail());
        self::assertSame($agent->getId(), $p[0]->getAgent()->getId());

        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Présent · 07:40');
    }

    public function testLaGueriteNePeutPasPointerUnAgentSmartphone(): void
    {
        $agent = $this->agent('S1');
        $this->client->loginUser($this->creerUtilisateur('garde@test.local', ['ROLE_GUERITE']));
        $this->client->request('GET', '/guerite/pointage');
        self::assertSelectorTextNotContains('body', 'AGENT S1');

        $this->client->request('POST', '/guerite/pointage/' . $agent->getId() . '/arrivee', [
            '_token' => 'peu-importe',
        ]);
        self::assertCount(0, $this->pointages());
    }

    public function testLaGueriteSansBoutonApresLaFermeture(): void
    {
        $this->agent('G1', Agent::MODE_GUERITE);
        $this->heure('08:30:00');
        $this->client->loginUser($this->creerUtilisateur('garde@test.local', ['ROLE_GUERITE']));

        $this->client->request('GET', '/guerite/pointage');

        self::assertSelectorTextContains('body', 'fermé depuis 08:00');
        self::assertSelectorNotExists('button.btn-arrive');
    }
}
