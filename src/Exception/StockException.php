<?php

namespace App\Exception;

/**
 * Erreur métier sur un mouvement de stock (stock insuffisant, variante ambiguë…).
 * Le message est destiné à être affiché tel quel à l'utilisateur.
 */
class StockException extends \DomainException
{
    public static function stockInsuffisant(string $libelle, int $disponible, int $demande): self
    {
        return new self(sprintf(
            'Stock insuffisant pour « %s » (disponible : %d, demandé : %d).',
            $libelle,
            $disponible,
            $demande
        ));
    }

    public static function varianteAmbigue(string $article): self
    {
        return new self(sprintf(
            'L\'article « %s » possède plusieurs variantes : précisez la variante concernée.',
            $article
        ));
    }

    public static function quantiteInvalide(int $quantite): self
    {
        return new self(sprintf('Quantité invalide : %d (un entier strictement positif est attendu).', $quantite));
    }
}
