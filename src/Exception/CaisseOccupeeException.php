<?php

namespace App\Exception;

/** Un autre décaissement est en cours : rien n'a été payé, il faut réessayer. */
class CaisseOccupeeException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Un autre décaissement est en cours : rien n\'a été payé. Réessayez dans un instant.');
    }
}
