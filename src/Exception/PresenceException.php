<?php

namespace App\Exception;

/**
 * Erreur métier de la gestion des présences (code d'activation expiré, téléphone déjà lié…).
 * Le message est destiné à être affiché tel quel à l'utilisateur.
 */
class PresenceException extends \DomainException
{
}
