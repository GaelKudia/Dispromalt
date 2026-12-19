<?php

namespace App\Tests\Integration\Controller;

use App\Entity\Notification;
use App\Entity\User;
use App\Service\NotificationJeton;
use App\Tests\Integration\OutilsBaseDeDonnees;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Bouton « Marquer comme lu » d'une notification push : le service worker n'a pas le
 * jeton CSRF de la page, chaque notification emporte un jeton lié à elle et à son
 * destinataire.
 */
class NotificationLuDepuisPushTest extends WebTestCase
{
    use OutilsBaseDeDonnees;

    private KernelBrowser $client;
    private User $agent;
    private User $autre;
    private Notification $notification;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->preparerBase();

        $this->agent = $this->creerUtilisateur('agent@test.local', []);
        $this->autre = $this->creerUtilisateur('autre@test.local', []);
        $this->notification = (new Notification())
            ->setUser($this->agent)
            ->setTitle('Devis #42 décaissé')
            ->setMessage('Vous pouvez venir retirer l\'argent à la caisse.')
            ->setType('success')
            ->setUrl('/dashboard');
        $this->em()->persist($this->notification);
        $this->em()->flush();
    }

    private function jeton(User $pour): string
    {
        return static::getContainer()->get(NotificationJeton::class)
            ->pour((int) $this->notification->getId(), (int) $pour->getId());
    }

    private function marquer(User $connecte, string $jeton): void
    {
        $this->client->loginUser($connecte);
        $this->client->request(
            'POST',
            '/api/notifications/' . $this->notification->getId() . '/lu-depuis-push',
            server: ['HTTP_X_NOTIFICATION_JETON' => $jeton]
        );
    }

    private function estLue(): bool
    {
        return $this->relire(Notification::class, (int) $this->notification->getId())->isRead();
    }

    public function testLeDestinataireMarqueSaNotificationCommeLue(): void
    {
        $this->marquer($this->agent, $this->jeton($this->agent));

        self::assertResponseIsSuccessful();
        self::assertTrue($this->estLue());
    }

    public function testSansJetonLaNotificationResteNonLue(): void
    {
        $this->marquer($this->agent, '');

        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->estLue());
    }

    public function testUnJetonFauxEstRefuse(): void
    {
        $this->marquer($this->agent, str_repeat('a', 64));

        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->estLue());
    }

    public function testUnAutreCompteNePeutPasMarquerLaNotificationDuDestinataire(): void
    {
        // Même avec un jeton calculé pour lui, il n'est pas le destinataire.
        $this->marquer($this->autre, $this->jeton($this->autre));

        self::assertResponseStatusCodeSame(404);
        self::assertFalse($this->estLue());
    }

    public function testLeJetonDuDestinataireNeServitPasAUnAutreCompte(): void
    {
        $this->marquer($this->autre, $this->jeton($this->agent));

        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->estLue());
    }
}
