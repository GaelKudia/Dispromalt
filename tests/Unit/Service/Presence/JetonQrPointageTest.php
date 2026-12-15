<?php

namespace App\Tests\Unit\Service\Presence;

use App\Service\Presence\JetonQrPointage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Jeton du QR de la borne : signé, renouvelé toutes les 30 s, accepté 30 à 60 s.
 */
class JetonQrPointageTest extends TestCase
{
    private MockClock $horloge;

    protected function setUp(): void
    {
        // 06:00:00 UTC pile : début d'un créneau de 30 s
        $this->horloge = new MockClock('2026-12-15 06:00:00 UTC');
    }

    private function jetons(string $secret = 'secret-de-test'): JetonQrPointage
    {
        return new JetonQrPointage($this->horloge, $secret);
    }

    public function testJetonFraisAccepte(): void
    {
        $g = $this->jetons()->generer();

        self::assertSame(JetonQrPointage::TYPE_ARRIVEE, $this->jetons()->verifier($g['jeton']));
        self::assertSame(30, $g['expireDans']);
    }

    public function testLeJetonChangeToutesLesTrenteSecondes(): void
    {
        $premier = $this->jetons()->generer()['jeton'];
        $this->horloge->sleep(29);
        self::assertSame($premier, $this->jetons()->generer()['jeton']);
        self::assertSame(1, $this->jetons()->generer()['expireDans']);

        $this->horloge->sleep(1);
        self::assertNotSame($premier, $this->jetons()->generer()['jeton']);
    }

    public function testJetonDuCreneauPrecedentEncoreAccepte(): void
    {
        $jeton = $this->jetons()->generer()['jeton'];
        $this->horloge->sleep(59);

        self::assertNotNull($this->jetons()->verifier($jeton));
    }

    public function testJetonPerimeApresUneMinute(): void
    {
        $jeton = $this->jetons()->generer()['jeton'];
        $this->horloge->sleep(60);

        self::assertNull($this->jetons()->verifier($jeton));
    }

    public function testJetonDuFuturRefuse(): void
    {
        $this->horloge->sleep(30);
        $futur = $this->jetons()->generer()['jeton'];
        $this->horloge->modify('-30 seconds');

        self::assertNull($this->jetons()->verifier($futur));
    }

    public function testSignatureFalsifieeOuAutreSecretRefusee(): void
    {
        $jeton = $this->jetons()->generer()['jeton'];
        $falsifie = substr($jeton, 0, -1) . (str_ends_with($jeton, 'A') ? 'B' : 'A');

        self::assertNull($this->jetons()->verifier($falsifie));
        self::assertNull($this->jetons('autre-secret')->verifier($jeton));
    }

    public function testFormatsAberrantsRefuses(): void
    {
        foreach (['', 'abc', 'A.1.x', 'D.' . intdiv(time(), 30) . '.' . str_repeat('a', 22), str_repeat('A', 500)] as $jeton) {
            self::assertNull($this->jetons()->verifier($jeton), $jeton);
        }
    }
}
