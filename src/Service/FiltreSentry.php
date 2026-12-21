<?php

namespace App\Service;

use Sentry\Event;
use Sentry\Logs\Log;

/** Retire les données personnelles et les codes d'activation de ce qui part vers Sentry. */
final class FiltreSentry
{
    private const REMPLACEMENTS = [
        // Le code d'activation d'un téléphone vaut un mot de passe à usage unique.
        '#(/activer/)[A-Za-z0-9_-]{20,}#'                    => '$1[code]',
        '#[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)+#' => '[email]',
        // MySQL recopie la valeur saisie : « Duplicate entry 'Jean' for key ... ».
        "#(Duplicate entry |Incorrect \\w+ value: )'.*?'(?= for )#s" => "$1'[valeur]'",
    ];

    /** @return \Closure(Event): Event */
    public function pourEvenement(): \Closure
    {
        return function (Event $event): Event {
            $event->setRequest($this->nettoyer($event->getRequest()));

            if ($event->getTransaction() !== null) {
                $event->setTransaction($this->nettoyer($event->getTransaction()));
            }
            if ($event->getMessage() !== null) {
                $event->setMessage(
                    $this->nettoyer($event->getMessage()),
                    $this->nettoyer($event->getMessageParams()),
                    $this->nettoyer($event->getMessageFormatted()),
                );
            }
            foreach ($event->getExceptions() as $exception) {
                $exception->setValue($this->nettoyer($exception->getValue()));
            }
            foreach ($event->getContexts() as $nom => $contexte) {
                $event->setContext($nom, $this->nettoyer($contexte));
            }
            foreach ($event->getSpans() as $span) {
                $span->setDescription($this->nettoyer($span->getDescription()));
                $span->setData($this->nettoyer($span->getData()));
            }

            return $event;
        };
    }

    /** @return \Closure(Log): Log */
    public function pourJournal(): \Closure
    {
        return function (Log $log): Log {
            $log->setBody($this->nettoyer($log->getBody()));
            foreach ($log->attributes()->toSimpleArray() as $cle => $valeur) {
                $log->setAttribute($cle, $this->nettoyer($valeur));
            }

            return $log;
        };
    }

    /**
     * @template T
     *
     * @param T $valeur
     *
     * @return T
     */
    private function nettoyer(mixed $valeur): mixed
    {
        if (is_array($valeur)) {
            return array_map($this->nettoyer(...), $valeur);
        }

        return is_string($valeur)
            ? (preg_replace(array_keys(self::REMPLACEMENTS), array_values(self::REMPLACEMENTS), $valeur) ?? '[illisible]')
            : $valeur;
    }
}
