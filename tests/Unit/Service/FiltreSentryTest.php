<?php

namespace App\Tests\Unit\Service;

use App\Service\FiltreSentry;
use PHPUnit\Framework\TestCase;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\Logs\Log;
use Sentry\Logs\LogLevel;
use Sentry\Tracing\Span;

/** Rien de personnel ne doit partir vers Sentry. */
final class FiltreSentryTest extends TestCase
{
    private const CODE = 'AbCdEfGhIjKlMnOpQrStUvWx_-12';

    public function testLeCodeDActivationEtLesEmailsSontRetiresDUneErreur(): void
    {
        $span = (new Span())->setDescription('GET /pointage/activer/' . self::CODE);
        $span->setData(['url.full' => 'https://exemple.test/pointage/activer/' . self::CODE]);

        $event = Event::createEvent();
        $event->setRequest(['url' => 'https://exemple.test/pointage/activer/' . self::CODE, 'method' => 'GET']);
        $event->setExceptions([new ExceptionDataBag(new \RuntimeException('Compte jean.k@exemple.cd introuvable'))]);
        $event->setSpans([$span]);

        $propre = (new FiltreSentry())->pourEvenement()($event);

        self::assertSame('https://exemple.test/pointage/activer/[code]', $propre->getRequest()['url']);
        self::assertSame('GET', $propre->getRequest()['method']);
        self::assertSame('Compte [email] introuvable', $propre->getExceptions()[0]->getValue());
        self::assertSame('GET /pointage/activer/[code]', $span->getDescription());
        self::assertSame('https://exemple.test/pointage/activer/[code]', $span->getData('url.full'));
    }

    public function testLaValeurRecopieeParMysqlEstRetiree(): void
    {
        $event = Event::createEvent();
        $event->setExceptions([new ExceptionDataBag(new \RuntimeException(
            "SQLSTATE[23000]: 1062 Duplicate entry 'Jean d'Arc' for key 'uniq_nom'"
        ))]);

        $propre = (new FiltreSentry())->pourEvenement()($event);

        self::assertSame(
            "SQLSTATE[23000]: 1062 Duplicate entry '[valeur]' for key 'uniq_nom'",
            $propre->getExceptions()[0]->getValue()
        );
    }

    public function testLesJournauxSontNettoyesSansPerdreLesIdentifiantsTechniques(): void
    {
        $log = new Log(microtime(true), str_repeat('a', 32), LogLevel::error(), 'Échec pour jean@exemple.cd');
        $log->setAttribute('error', 'refus de jean@exemple.cd');
        $log->setAttribute('user_id', 12);

        $propre = (new FiltreSentry())->pourJournal()($log);

        self::assertSame('Échec pour [email]', $propre->getBody());
        self::assertSame('refus de [email]', $propre->attributes()->toSimpleArray()['error']);
        self::assertSame(12, $propre->attributes()->toSimpleArray()['user_id']);
    }
}
