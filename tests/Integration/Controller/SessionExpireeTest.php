<?php

namespace App\Tests\Integration\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Session expirée pendant qu'une page est ouverte : la cloche interroge le serveur toutes
 * les 15 secondes et doit recevoir un 401 en JSON, pas la page de connexion.
 */
class SessionExpireeTest extends WebTestCase
{
    private const CLE_PAGE_DEMANDEE = '_security.main.target_path';

    public function testLaClocheRecoitUn401EnJson(): void
    {
        $client = static::createClient();
        $client->xmlHttpRequest('GET', '/api/notifications', server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertJson((string) $client->getResponse()->getContent());
        // Sinon l'utilisateur arriverait sur du JSON brut après s'être reconnecté.
        self::assertFalse($client->getRequest()->getSession()->has(self::CLE_PAGE_DEMANDEE));
    }

    /** Page ouverte avant la mise à jour : son ancien script n'envoie pas X-Requested-With. */
    public function testLAncienScriptDeLaClocheRecoitAussiUn401(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/notifications', server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseStatusCodeSame(401);
        self::assertFalse($client->getRequest()->getSession()->has(self::CLE_PAGE_DEMANDEE));
    }

    public function testUnePageEstToujoursRenvoyeeVersLaConnexion(): void
    {
        $client = static::createClient();
        $client->request('GET', '/dashboard');

        self::assertResponseRedirects();
        self::assertStringEndsWith('/login', (string) $client->getResponse()->headers->get('Location'));
        self::assertStringEndsWith('/dashboard', (string) $client->getRequest()->getSession()->get(self::CLE_PAGE_DEMANDEE));
    }
}
