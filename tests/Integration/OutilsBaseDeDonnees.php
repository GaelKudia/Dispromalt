<?php

namespace App\Tests\Integration;

use App\Entity\Article;
use App\Entity\ArticleAttribut;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;

/**
 * Base de données de test (MariaDB) :
 *  - garde-fou : refuse toute base dont le nom ne finit pas par « _test »
 *    (le suffixe vient de when@test dans config/packages/doctrine.yaml) ;
 *  - schéma recréé depuis le mapping Doctrine une fois par lancement ;
 *  - toutes les tables vidées avant chaque test.
 *
 * Avant le premier lancement en local :
 *   php bin/console doctrine:database:create --if-not-exists --env=test
 */
trait OutilsBaseDeDonnees
{
    private static bool $schemaPret = false;

    protected function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    protected function preparerBase(): void
    {
        $em   = $this->em();
        $conn = $em->getConnection();

        $base = (string) $conn->getDatabase();
        if (!str_ends_with($base, '_test')) {
            throw new \RuntimeException(sprintf(
                'Refus : les tests effacent les données et la base « %s » n\'est pas une base de test (suffixe _test attendu).',
                $base
            ));
        }

        if (!self::$schemaPret) {
            $outil = new SchemaTool($em);
            $metadonnees = $em->getMetadataFactory()->getAllMetadata();
            $outil->dropDatabase();
            $outil->createSchema($metadonnees);
            self::$schemaPret = true;
        }

        $conn->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($conn->createSchemaManager()->listTableNames() as $table) {
            $conn->executeStatement('TRUNCATE TABLE ' . $conn->quoteIdentifier($table));
        }
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
    }

    /**
     * Crée un article et ses variantes.
     *
     * @param array<string, int> $variantes couleur => quantité ; [] = article sans variante
     */
    protected function creerArticle(string $nom, array $variantes = [], int $quantiteSansVariante = 0): Article
    {
        $article = (new Article())->setNom($nom)->setSeuilAlerte(0);
        $total = $variantes === [] ? $quantiteSansVariante : 0;

        foreach ($variantes as $couleur => $quantite) {
            $variante = (new ArticleAttribut())->setCouleur((string) $couleur)->setQuantite($quantite);
            $article->addAttribut($variante);
            $this->em()->persist($variante);
            $total += $quantite;
        }

        $article->setQuantite($total);
        $this->em()->persist($article);
        $this->em()->flush();

        return $article;
    }

    /** @param string[] $roles */
    protected function creerUtilisateur(string $email, array $roles): User
    {
        $user = (new User())->setEmail($email)->setRoles($roles)->setPassword('non-utilise-en-test');
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    /** Recharge une entité depuis la base (et non depuis la mémoire de Doctrine). */
    protected function relire(string $classe, int $id): object
    {
        $this->em()->clear();

        return $this->em()->find($classe, $id);
    }
}
