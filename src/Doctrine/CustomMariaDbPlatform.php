<?php

namespace App\Doctrine;

use Doctrine\DBAL\Platforms\MariaDBPlatform;

/**
 * Contourne le bug DBAL 3.10.7 + MariaDB 10.4 qui génère une requête
 * invalide sur information_schema.COLLATION_CHARACTER_SET_APPLICABILITY
 * en forçant l'utilisation de MariaDBPlatform au lieu de MySQL80Platform.
 */
class CustomMariaDbPlatform extends MariaDBPlatform
{
    public function getName(): string
    {
        return 'mariadb-10.4.28';
    }
}
