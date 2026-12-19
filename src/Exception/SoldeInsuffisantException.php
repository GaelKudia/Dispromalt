<?php

namespace App\Exception;

/** La caisse n'a pas assez d'argent, dans cette devise, pour payer un devis. */
class SoldeInsuffisantException extends \RuntimeException
{
    public function __construct(float $solde, float $montant, string $devise)
    {
        $format = static fn (float $v): string => number_format($v, 2, ',', ' ') . ' ' . $devise;

        parent::__construct(sprintf('Solde insuffisant : %s en caisse, %s demandés.', $format($solde), $format($montant)));
    }
}
