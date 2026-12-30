<?php

namespace App\Tests\Integration\Controller;

use App\Entity\Bat;
use App\Entity\Notification;
use App\Entity\Service;
use App\Entity\User;
use App\Tests\Integration\OutilsBaseDeDonnees;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Circuit BAT : commercial → infographie → chef → client → coordonnateur → comptabilité → Digitale → Déco-Pub.
 */
class CircuitBatTest extends WebTestCase
{
    use OutilsBaseDeDonnees;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->preparerBase();

        foreach ([
            ['Commercial', Service::BAT_COMMERCIAL, 'commercial', 'chefcommercial'],
            ['Infographie', Service::BAT_INFOGRAPHIE, 'infographe', 'chefinfo'],
            ['Numérique', Service::BAT_IMPRESSION, 'digitale', null],
            ['Déco-Pub', Service::BAT_DECO_PUB, 'decopub', null],
            ['Entretien', null, 'autre', null],
        ] as [$nom, $fonction, $agent, $chef]) {
            $service = (new Service())->setNom($nom)->setFonctionBat($fonction);
            $this->em()->persist($service);
            $this->creerUtilisateur($agent . '@test.local', [])->setService($service);
            if ($chef !== null) {
                $this->creerUtilisateur($chef . '@test.local', [])->setService($service)->setIsChefService(true);
            }
        }
        $this->creerUtilisateur('coordon@test.local', ['ROLE_COORDON']);
        $this->creerUtilisateur('compta@test.local', ['ROLE_COMPTA']);
        $this->creerUtilisateur('dg@test.local', ['ROLE_DG']);
        $this->creerUtilisateur('pdg@test.local', [])->setIsPDG(true);
        $this->creerUtilisateur('admin@test.local', ['ROLE_ADMIN']);
        $this->em()->flush();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove(static::getContainer()->getParameter('app.bat_dossier'));
        parent::tearDown();
    }

    private function connecter(string $nom): void
    {
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['email' => $nom . '@test.local']));
    }

    private function ouvrir(string $nom, string $url): Crawler
    {
        $this->connecter($nom);

        return $this->client->request('GET', $url);
    }

    private function creer(string $soudure = '1'): int
    {
        $page = $this->ouvrir('commercial', '/dashboard/bat/nouveau');
        $this->client->submit($page->filter('form[name=bat]')->form([
            'bat[client]' => 'Les Moissonneurs', 'bat[contactClient]' => 'Client, 0990000000', 'bat[numeroFacture]' => '602/PF/026',
            'bat[taille]' => '5 x 12 m', 'bat[quantite]' => '2', 'bat[dateLivraison]' => '2030-01-15',
            'bat[media]' => 'VINYL', 'bat[soudure]' => $soudure, 'bat[finissage]' => 'DECO_PUB',
        ]));
        self::assertResponseRedirects();

        return (int) basename((string) $this->client->getResponse()->headers->get('Location'));
    }

    /** Envoie l'action comme depuis la fiche, avec le jeton de la page. */
    private function agir(string $nom, int $id, string $action, array $donnees = [], array $fichiers = []): void
    {
        $page  = $this->ouvrir($nom, "/dashboard/bat/$id");
        self::assertResponseIsSuccessful();
        $jeton = $page->filter('.bat input[name=_token]');
        $this->client->request('POST', "/dashboard/bat/$id/$action", $donnees + [
            '_token' => $jeton->count() > 0 ? $jeton->attr('value') : 'absent',
            'etape'  => $this->statut($id),
        ], $fichiers);
    }

    private function image(string $contenu = self::PNG): UploadedFile
    {
        $chemin = tempnam(sys_get_temp_dir(), 'bat');
        file_put_contents($chemin, base64_decode($contenu));

        return new UploadedFile($chemin, 'visuel.png', 'image/png', null, true);
    }

    private function statut(int $id): string
    {
        return $this->relire(Bat::class, $id)->getStatut();
    }

    /** Ajoute un visuel au brouillon de l'infographie. */
    private function ajouterImage(int $id, string $nom = 'infographe', string $contenu = self::PNG): void
    {
        $this->agir($nom, $id, 'image', ['support' => 'Bâche', 'taille' => '5 x 12 m', 'emplacement' => 'Façade', 'quantite' => '2'], ['image' => $this->image($contenu)]);
    }

    /** Ajoute un visuel puis envoie la version. */
    private function deposer(int $id, string $nom = 'infographe'): void
    {
        $this->ajouterImage($id, $nom);
        $this->agir($nom, $id, 'visuel', ['travail' => 'BAT']);
    }

    private function imagesDuBrouillon(int $id): int
    {
        return count($this->relire(Bat::class, $id)->getBrouillon()?->getImages() ?? []);
    }

    private function accorder(int $id, int $version = 1): void
    {
        $this->agir('commercial', $id, 'accord-client', [
            'version' => $version, 'nom_client' => 'Pasteur Paul', 'signature' => 'data:image/png;base64,' . self::PNG,
        ]);
    }

    /** Amène une fiche neuve jusqu'au statut voulu. */
    private function jusqua(string $statut): int
    {
        $id = $this->creer();
        $etapes = [
            fn () => $this->agir('infographe', $id, 'prendre'),
            fn () => $this->deposer($id),
            fn () => $this->agir('chefinfo', $id, 'valider'),
            fn () => $this->accorder($id),
            fn () => $this->agir('coordon', $id, 'valider'),
            fn () => $this->agir('compta', $id, 'valider'),
            fn () => $this->agir('digitale', $id, 'valider'),
            fn () => $this->agir('decopub', $id, 'valider'),
        ];
        while ($this->statut($id) !== $statut) {
            $etape = array_shift($etapes);
            self::assertNotNull($etape, "Statut $statut jamais atteint");
            $etape();
        }

        return $id;
    }

    /** @return string[] */
    private function titres(string $nom): array
    {
        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => $nom . '@test.local']);

        return array_map(static fn (Notification $n) => $n->getTitle(), $this->em()->getRepository(Notification::class)->findBy(['user' => $user]));
    }

    public function testUneFicheVaDuCommercialALaLivraison(): void
    {
        $id  = $this->jusqua(Bat::STATUT_LIVRE);
        $bat = $this->relire(Bat::class, $id);

        self::assertSame(sprintf('001/%03d', (int) date('Y') % 1000), $bat->getNumero());
        self::assertSame('Pasteur Paul', $bat->getVisuel()->getAccordNom());
        self::assertSame(
            ['commercial', 'infographe', 'infographe', 'chefinfo', 'commercial', 'coordon', 'compta', 'digitale', 'decopub'],
            $bat->getSuivis()->map(static fn ($s) => strstr($s->getPar(), '@', true))->toArray()
        );
        self::assertContains('🎨 Nouvelle fiche BAT', $this->titres('infographe'));
        self::assertContains('🎨 BAT à contrôler', $this->titres('chefinfo'));
        self::assertContains('✍️ BAT à faire valider par le client', $this->titres('commercial'));
        self::assertContains('🧾 BAT à certifier', $this->titres('coordon'));
        self::assertContains('🧾 BAT à viser', $this->titres('compta'));
        self::assertContains('🖨️ Bon pour impression', $this->titres('digitale'));
        self::assertContains('🚚 Imprimé, à livrer', $this->titres('decopub'));
        self::assertContains('✅ BAT livré', $this->titres('commercial'));
    }

    #[DataProvider('mauvaisActeurs')]
    public function testPersonneNeSauteUneEtape(string $statut, array $acteurs): void
    {
        $id = $this->jusqua($statut);
        foreach ($acteurs as $nom) {
            $this->connecter($nom);
            // Jeton valide pris sur une fiche ouverte par ce compte, si elle lui est visible
            $page  = $this->client->request('GET', "/dashboard/bat/$id");
            $jeton = $page->filter('.bat input[name=_token]');
            foreach (['valider', 'accord-client', 'image', 'visuel', 'prendre'] as $action) {
                $this->client->request('POST', "/dashboard/bat/$id/$action", [
                    '_token' => $jeton->count() > 0 ? $jeton->attr('value') : 'absent', 'etape' => $statut, 'travail' => 'BAT',
                    'version' => 1, 'nom_client' => 'X', 'signature' => 'data:image/png;base64,' . self::PNG,
                ]);
                self::assertSame($statut, $this->statut($id), "$nom / $action");
            }
        }
    }

    public static function mauvaisActeurs(): iterable
    {
        yield 'chef infographie' => [Bat::STATUT_ATTENTE_CHEF, ['infographe', 'commercial', 'coordon', 'compta', 'digitale', 'dg']];
        yield 'client'           => [Bat::STATUT_ATTENTE_CLIENT, ['infographe', 'chefinfo', 'coordon', 'compta', 'digitale', 'dg']];
        yield 'coordon'          => [Bat::STATUT_ATTENTE_COORDON, ['commercial', 'chefinfo', 'compta', 'digitale', 'dg']];
        yield 'compta'           => [Bat::STATUT_ATTENTE_COMPTA, ['commercial', 'coordon', 'digitale', 'dg', 'pdg']];
        yield 'impression'       => [Bat::STATUT_ATTENTE_IMPRESSION, ['commercial', 'coordon', 'compta', 'decopub', 'dg']];
        yield 'livraison'        => [Bat::STATUT_ATTENTE_LIVRAISON, ['commercial', 'coordon', 'compta', 'digitale', 'dg']];
    }

    public function testUnNouveauVisuelDemandeUnNouvelAccordDuClient(): void
    {
        $id = $this->jusqua(Bat::STATUT_ATTENTE_COORDON);
        $this->agir('coordon', $id, 'renvoyer', ['motif' => '  ']);
        self::assertSame(Bat::STATUT_ATTENTE_COORDON, $this->statut($id), 'motif obligatoire');
        $this->agir('coordon', $id, 'renvoyer', ['motif' => 'Date fausse']);
        self::assertSame(Bat::STATUT_EN_COURS, $this->statut($id));
        self::assertContains('↩️ BAT à corriger', $this->titres('infographe'));

        $this->deposer($id);
        $this->agir('chefinfo', $id, 'valider');
        $bat = $this->relire(Bat::class, $id);
        self::assertSame(Bat::STATUT_ATTENTE_CLIENT, $bat->getStatut());
        self::assertSame(2, $bat->getVisuel()->getVersion());
        self::assertFalse($bat->getVisuel()->isAccorde());

        $this->accorder($id, 1); // page restée ouverte sur l'ancienne version
        self::assertSame(Bat::STATUT_ATTENTE_CLIENT, $this->statut($id));
        $this->accorder($id, 2);
        self::assertSame(Bat::STATUT_ATTENTE_COORDON, $this->statut($id));
    }

    public function testLAccordPapierExigeUnFichierEtLaSignatureUneVraieImage(): void
    {
        $id = $this->jusqua(Bat::STATUT_ATTENTE_CLIENT);
        $this->agir('commercial', $id, 'accord-client', ['version' => 1, 'nom_client' => 'Paul', 'signature' => 'data:image/png;base64,AAAA']);
        self::assertSame(Bat::STATUT_ATTENTE_CLIENT, $this->statut($id));
        $this->agir('commercial', $id, 'accord-client', ['version' => 1, 'nom_client' => 'Paul'], ['papier' => $this->image()]);
        self::assertSame(Bat::STATUT_ATTENTE_COORDON, $this->statut($id));
        self::assertSame('PAPIER', $this->relire(Bat::class, $id)->getVisuel()->getAccordMode());
    }

    public function testUnFichierDeguiseEnImageEstRefuse(): void
    {
        $id = $this->jusqua(Bat::STATUT_EN_COURS);
        $this->ajouterImage($id, 'infographe', base64_encode('<html><script>1</script></html>'));
        self::assertSame(0, $this->imagesDuBrouillon($id));
        $this->agir('infographe', $id, 'visuel', ['travail' => 'BAT']);
        self::assertSame(Bat::STATUT_EN_COURS, $this->statut($id), 'rien à envoyer sans visuel');
    }

    public function testLeVisuelDuChefNAttendPasSonPropreVisa(): void
    {
        $id = $this->jusqua(Bat::STATUT_EN_COURS);
        $this->deposer($id, 'chefinfo');
        self::assertSame(Bat::STATUT_ATTENTE_CLIENT, $this->statut($id));
    }

    public function testUnProblemeDePaiementGardeLAccordEtPrevientLeCommercial(): void
    {
        $id = $this->jusqua(Bat::STATUT_ATTENTE_COMPTA);
        $this->agir('compta', $id, 'signaler', ['motif' => 'Facture non payée']);
        self::assertSame(Bat::STATUT_ATTENTE_COMPTA, $this->statut($id));
        self::assertContains('⚠️ BAT bloqué à la comptabilité', $this->titres('commercial'));
    }

    public function testUnDoubleClicNeFranchitPasDeuxEtapes(): void
    {
        // L'administrateur a le rôle coordonnateur ET comptabilité
        $id = $this->jusqua(Bat::STATUT_ATTENTE_COORDON);
        $this->agir('admin', $id, 'valider', ['etape' => Bat::STATUT_ATTENTE_COORDON]);
        $this->agir('admin', $id, 'valider', ['etape' => Bat::STATUT_ATTENTE_COORDON]);
        self::assertSame(Bat::STATUT_ATTENTE_COMPTA, $this->statut($id));
    }

    public function testQuiVoitQuoi(): void
    {
        $id = $this->creer();
        foreach (['commercial' => 200, 'chefcommercial' => 200, 'infographe' => 200, 'coordon' => 200, 'dg' => 200, 'pdg' => 200, 'admin' => 200,
            'compta' => 403, 'digitale' => 403, 'decopub' => 403, 'autre' => 403] as $nom => $code) {
            $this->ouvrir($nom, "/dashboard/bat/$id");
            self::assertSame($code, $this->client->getResponse()->getStatusCode(), $nom);
            $this->ouvrir($nom, '/dashboard/bat?filtre=tous');
            self::assertSame($nom === 'autre' ? 403 : 200, $this->client->getResponse()->getStatusCode(), $nom);
            $contenu = (string) $this->client->getResponse()->getContent();
            self::assertSame($code === 200, str_contains($contenu, 'Les Moissonneurs'), $nom);
        }
        $this->ouvrir('coordon', '/dashboard/bat/nouveau');
        self::assertResponseStatusCodeSame(403);
    }

    public function testLesResponsablesVoientToutesLesFichesEtLeurStadeSansAgir(): void
    {
        $services = $this->em()->getRepository(Service::class);
        // Chef d'un service hors circuit (Entretien), comme Confection ou Intendance en production
        $this->creerUtilisateur('chefautre@test.local', [])->setService($services->findOneBy(['nom' => 'Entretien']))->setIsChefService(true);
        $this->creerUtilisateur('chefnumerique@test.local', [])->setService($services->findOneBy(['nom' => 'Numérique']))->setIsChefService(true);
        $this->creerUtilisateur('chefcompta@test.local', ['ROLE_CHEF_COMPTA']);
        $this->creerUtilisateur('adjoint@test.local', ['ROLE_ADJOINT_CHEF_COMPTA']);
        $this->em()->flush();

        $id = $this->jusqua(Bat::STATUT_ATTENTE_COORDON);
        foreach (['chefautre', 'chefnumerique', 'chefcompta', 'adjoint', 'chefcommercial', 'chefinfo', 'dg', 'pdg', 'coordon', 'admin'] as $nom) {
            $liste = $this->ouvrir($nom, '/dashboard/bat?filtre=tous')->filter('.bat tbody')->text();
            self::assertStringContainsString('Les Moissonneurs', $liste, $nom);
            self::assertStringContainsString('Étape 5 sur 8 À faire par : Coordonnateur Depuis le ' . date('d/m/Y'), $liste, $nom);
            $fiche = $this->ouvrir($nom, "/dashboard/bat/$id");
            self::assertResponseIsSuccessful($nom);
            self::assertCount(in_array($nom, ['coordon', 'admin'], true) ? 1 : 0, $fiche->filter('form[action$="/valider"]'), $nom);
        }
        foreach (['chefautre', 'chefnumerique', 'chefcompta', 'dg'] as $nom) {
            $this->agir($nom, $id, 'valider');
            self::assertSame(Bat::STATUT_ATTENTE_COORDON, $this->statut($id), "$nom voit sans agir");
        }
        // Les employés gardent leur vue
        foreach (['compta', 'digitale', 'decopub', 'autre'] as $nom) {
            $this->ouvrir($nom, "/dashboard/bat/$id");
            self::assertResponseStatusCodeSame(403, $nom);
        }
    }

    public function testLeChefDUnAtelierVoitToutMaisNeCompteQueSesFichesATraiter(): void
    {
        $id = $this->jusqua(Bat::STATUT_ATTENTE_COORDON);
        [$d1, $d2] = $this->creerAteliers();
        $this->creerUtilisateur('chefdigital1@test.local', [])->setService($this->em()->find(Service::class, $d1->getId()))->setIsChefService(true);
        $this->em()->flush();
        $this->agir('coordon', $id, 'valider', ['atelier' => $d2->getId()]);
        $this->agir('compta', $id, 'valider');

        $page = $this->ouvrir('chefdigital1', '/dashboard/bat');
        self::assertStringContainsString('À traiter (0)', $page->filter('.nav-tabs')->text());
        self::assertStringNotContainsString('Les Moissonneurs', $page->filter('.bat tbody')->text());
        self::assertStringContainsString('À faire par : Digital 2', $this->ouvrir('chefdigital1', '/dashboard/bat?filtre=tous')->filter('.bat tbody')->text());
    }

    public function testLeFichierSuitLesDroitsDeLaFiche(): void
    {
        $id  = $this->jusqua(Bat::STATUT_ATTENTE_COORDON);
        $visuel = $this->relire(Bat::class, $id)->getVisuel();
        foreach (['/dashboard/bat/image/' . $visuel->getImages()[0]->getId(), '/dashboard/bat/fichier/' . $visuel->getId() . '/accord'] as $url) {
            $this->ouvrir('dg', $url);
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('Content-Type', 'image/png');
            $this->ouvrir('digitale', $url);
            self::assertResponseStatusCodeSame(403);
        }
    }

    public function testLaSoudureEstObligatoireEtFiltree(): void
    {
        $page = $this->ouvrir('commercial', '/dashboard/bat/nouveau');
        $this->client->submit($page->filter('form[name=bat]')->form(['bat[client]' => 'X']));
        self::assertStringContainsString('Précisez si la bâche doit être soudée.', (string) $this->client->getResponse()->getContent());

        $this->creer('1');
        $this->creer('0');
        self::assertCount(2, $this->ouvrir('dg', '/dashboard/bat')->filter('tbody tr'));
        $avec = $this->ouvrir('dg', '/dashboard/bat?soudure=1');
        self::assertCount(1, $avec->filter('tbody tr'));
        self::assertStringContainsString('À souder', $avec->filter('tbody')->text());
    }

    public function testLaFicheNeSeModifiePlusApresLAccordDuClient(): void
    {
        $id = $this->jusqua(Bat::STATUT_ATTENTE_CLIENT);
        $this->ouvrir('commercial', "/dashboard/bat/$id/modifier");
        self::assertResponseIsSuccessful();
        $this->accorder($id);
        $this->ouvrir('commercial', "/dashboard/bat/$id/modifier");
        self::assertResponseRedirects("/dashboard/bat/$id");
    }

    public function testAnnulerAvantImpressionSeulement(): void
    {
        $id = $this->jusqua(Bat::STATUT_ATTENTE_COMPTA);
        $this->agir('commercial', $id, 'annuler', ['motif' => 'Client absent']);
        self::assertSame(Bat::STATUT_ANNULE, $this->statut($id));

        $id = $this->jusqua(Bat::STATUT_ATTENTE_IMPRESSION);
        self::assertCount(0, $this->ouvrir('commercial', "/dashboard/bat/$id")->filter('form[action$="/annuler"]'));
    }

    public function testLAdministrateurRattacheLesServices(): void
    {
        $service = $this->em()->getRepository(Service::class)->findOneBy(['nom' => 'Entretien']);
        $page = $this->ouvrir('admin', '/dashboard/bat/services');
        $this->client->submit($page->filter('.bat form')->form(['fonction[' . $service->getId() . ']' => Service::BAT_DECO_PUB]));
        self::assertSame(Service::BAT_DECO_PUB, $this->relire(Service::class, $service->getId())->getFonctionBat());
        $this->ouvrir('dg', '/dashboard/bat/services');
        self::assertResponseStatusCodeSame(403);
    }

    public function testLaFicheSImprimeAuFormatDuPapier(): void
    {
        $id = $this->jusqua(Bat::STATUT_ATTENTE_COMPTA);

        $page = $this->ouvrir('dg', "/dashboard/bat/$id/imprimer");
        self::assertResponseIsSuccessful();
        self::assertSame('N° ' . $this->relire(Bat::class, $id)->getNumero(), trim($page->filter('.numero')->text()));
        self::assertStringContainsString('Les Moissonneurs', $page->filter('.commande')->text());
        self::assertStringContainsString('BÂCHE À SOUDER', $page->filter('.campagne')->text());
        self::assertSame(1, $page->filter('.cellule-finissage .case')->reduce(static fn (Crawler $c) => trim($c->text()) !== '')->count());
        self::assertStringContainsString('Pasteur Paul', $page->filter('.signatures')->text());
        self::assertStringContainsString('coordon@test.local', $page->filter('.signatures')->text());
        self::assertStringContainsString('chefinfo@test.local', $page->filter('.visas-info')->text());
        self::assertCount(1, $page->filter('.filigrane'), 'Pas encore visée : filigrane PROJET');
        self::assertCount(0, $page->filter('.tampon'));

        $this->agir('compta', $id, 'valider');
        $page = $this->ouvrir('digitale', "/dashboard/bat/$id/imprimer");
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('.tampon'));
        self::assertCount(0, $page->filter('.filigrane'));
        self::assertStringContainsString('compta@test.local', $page->filter('.signatures')->text());

        $this->ouvrir('autre', "/dashboard/bat/$id/imprimer");
        self::assertResponseStatusCodeSame(403);
    }

    public function testUnRenvoiEffaceLesVisasDeLaFicheImprimee(): void
    {
        $id = $this->jusqua(Bat::STATUT_ATTENTE_IMPRESSION);
        $this->agir('digitale', $id, 'renvoyer', ['motif' => 'Couleurs fausses']);
        self::assertSame(Bat::STATUT_EN_COURS, $this->statut($id));

        $page = $this->ouvrir('dg', "/dashboard/bat/$id/imprimer");
        self::assertStringNotContainsString('coordon@test.local', $page->filter('.signatures')->text());
        self::assertStringNotContainsString('compta@test.local', $page->filter('.signatures')->text());
        self::assertCount(1, $page->filter('.filigrane'));
        self::assertCount(0, $page->filter('.tampon'));
    }

    public function testLApercuDuVisuelEstUneImageJpgOuPng(): void
    {
        $id = $this->jusqua(Bat::STATUT_EN_COURS);
        $this->ajouterImage($id, 'infographe', base64_encode("%PDF-1.4\n%\xE2\xE3\xCF\xD3\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF"));
        self::assertSame(0, $this->imagesDuBrouillon($id));
        $this->client->followRedirect();
        self::assertStringContainsString('JPG ou PNG', (string) $this->client->getResponse()->getContent());
    }

    public function testLInfographiePrepareSesVisuelsEtSesCouleurs(): void
    {
        $id   = $this->jusqua(Bat::STATUT_EN_COURS);
        $page = $this->ouvrir('infographe', "/dashboard/bat/$id");
        self::assertCount(1, $page->filter('#preparation form[action$="/image"]'));
        self::assertCount(0, $page->filter('form[action$="/visuel"]'), 'rien à envoyer sans visuel');
        self::assertCount(0, $this->ouvrir('chefinfo', "/dashboard/bat/$id")->filter('#preparation .bat-image-edition'));

        $this->ajouterImage($id);
        $this->ajouterImage($id);
        $this->agir('infographe', $id, 'couleur', ['hex' => '#ff0000', 'pantone' => ' 485 C ']);
        $brouillon = $this->relire(Bat::class, $id)->getBrouillon();
        [$premiere, $seconde] = $brouillon->getImages();
        self::assertSame('C 0 % · M 100 % · J 100 % · N 0 %', $brouillon->getCouleurs()[0]->getCmjn());
        self::assertSame('485 C', $brouillon->getCouleurs()[0]->getPantone());

        $this->agir('infographe', $id, "image/{$seconde->getId()}/decrire", ['support' => 'Vinyle', 'taille' => '3 x 2 m', 'emplacement' => 'Gombe', 'quantite' => '4']);
        $this->agir('infographe', $id, "image/{$seconde->getId()}/monter");
        $images = $this->relire(Bat::class, $id)->getBrouillon()->getImages();
        self::assertSame([$seconde->getId(), $premiere->getId()], array_map(static fn ($i) => $i->getId(), $images));
        self::assertSame(4, $images[0]->getQuantite());

        $page = $this->ouvrir('infographe', "/dashboard/bat/$id");
        self::assertCount(2, $page->filter('#preparation .bat-image-edition'));
        self::assertStringContainsString('485 C', $page->filter('#preparation .bat-couleurs')->text());
        self::assertCount(1, $page->filter('form[action$="/visuel"]'));

        $this->agir('infographe', $id, 'visuel', ['travail' => 'BAT']);
        $this->agir('chefinfo', $id, 'valider');
        $page = $this->ouvrir('commercial', "/dashboard/bat/$id");
        self::assertCount(2, $page->filter('.bat-image'));
        self::assertStringContainsString('Vinyle · 3 x 2 m · Gombe', $page->filter('.bat-image')->first()->text());
        self::assertCount(0, $page->filter('#preparation'));

        $page = $this->ouvrir('commercial', "/dashboard/bat/$id/imprimer");
        self::assertCount(2, $page->filter('.planche.n2 figure'));
        self::assertStringContainsString('485 C', $page->filter('.couleurs')->text());
    }

    public static function etapesDeReprise(): iterable
    {
        yield 'chez le chef'   => [Bat::STATUT_ATTENTE_CHEF];
        yield 'chez le client' => [Bat::STATUT_ATTENTE_CLIENT];
        yield 'chez le coordon, déjà signé' => [Bat::STATUT_ATTENTE_COORDON];
    }

    #[DataProvider('etapesDeReprise')]
    public function testLInfographeReprendSaVersionAvantLaCertification(string $statut): void
    {
        $id = $this->jusqua($statut);
        $page = $this->ouvrir('infographe', "/dashboard/bat/$id");
        self::assertCount(1, $page->filter('form[action$="/reprendre"]'));

        $this->agir('infographe', $id, 'reprendre', ['motif' => ' ']);
        self::assertSame($statut, $this->statut($id), 'motif obligatoire');
        $this->agir('infographe', $id, 'reprendre', ['motif' => 'Faute sur le téléphone']);
        $bat = $this->relire(Bat::class, $id);
        self::assertSame(Bat::STATUT_EN_COURS, $bat->getStatut());
        self::assertSame(2, $bat->getBrouillon()->getVersion());
        self::assertCount(1, $bat->getBrouillon()->getImages(), 'repart de la version envoyée');
        self::assertSame(Bat::TRACE_REPRISE, $bat->getSuivis()->last()->getAction());

        $repris = '✏️ BAT repris par l\'infographie';
        self::assertSame($statut !== Bat::STATUT_ATTENTE_CHEF, in_array($repris, $this->titres('commercial'), true));
        self::assertSame($statut === Bat::STATUT_ATTENTE_COORDON, in_array($repris, $this->titres('coordon'), true));
        self::assertNotContains('↩️ BAT à corriger', $this->titres('infographe'));

        // La version 2 repasse le chef, puis le client signe de nouveau
        $this->agir('infographe', $id, 'visuel', ['travail' => 'RETOUCHE']);
        self::assertSame(Bat::STATUT_ATTENTE_CHEF, $this->statut($id));
        $this->agir('chefinfo', $id, 'valider');
        $bat = $this->relire(Bat::class, $id);
        self::assertSame(Bat::STATUT_ATTENTE_CLIENT, $bat->getStatut());
        self::assertFalse($bat->getVisuel()->isAccorde());
        $this->accorder($id, 2);
        self::assertSame(Bat::STATUT_ATTENTE_COORDON, $this->statut($id));
    }

    public function testLaRepriseSArreteALaCertificationEtResteALInfographie(): void
    {
        $id = $this->jusqua(Bat::STATUT_ATTENTE_COORDON);
        foreach (['commercial', 'coordon', 'dg', 'admin'] as $nom) {
            $this->agir($nom, $id, 'reprendre', ['motif' => 'Essai']);
            self::assertSame(Bat::STATUT_ATTENTE_COORDON, $this->statut($id), $nom);
        }
        // Double clic : la seconde reprise trouve la fiche déjà en préparation
        $this->agir('infographe', $id, 'reprendre', ['motif' => 'Essai', 'etape' => Bat::STATUT_ATTENTE_COORDON]);
        $this->agir('infographe', $id, 'reprendre', ['motif' => 'Essai', 'etape' => Bat::STATUT_ATTENTE_COORDON]);
        self::assertSame(2, $this->relire(Bat::class, $id)->getDerniereVersion());

        $id = $this->jusqua(Bat::STATUT_ATTENTE_COMPTA);
        self::assertCount(0, $this->ouvrir('infographe', "/dashboard/bat/$id")->filter('form[action$="/reprendre"]'));
        $this->agir('infographe', $id, 'reprendre', ['motif' => 'Trop tard', 'etape' => Bat::STATUT_ATTENTE_COMPTA]);
        self::assertSame(Bat::STATUT_ATTENTE_COMPTA, $this->statut($id));

        // Le chef, à son étape, renvoie : pas de bouton de reprise en double
        $id = $this->jusqua(Bat::STATUT_ATTENTE_CHEF);
        self::assertCount(0, $this->ouvrir('chefinfo', "/dashboard/bat/$id")->filter('form[action$="/reprendre"]'));
    }

    /** Le commercial crée le lien du client ; rend son jeton. */
    private function lienClient(int $id): string
    {
        $this->agir('commercial', $id, 'lien-client');
        $jeton = $this->relire(Bat::class, $id)->getVisuel()->getLienJeton();
        self::assertNotNull($jeton);

        return $jeton;
    }

    /** Ouvre la page du client sans être connecté. */
    private function pageClient(string $jeton): Crawler
    {
        $this->client->getCookieJar()->clear();

        return $this->client->request('GET', "/bat/client/$jeton");
    }

    public function testLeClientValideLeBatDepuisLeLienRecu(): void
    {
        $id = $this->jusqua(Bat::STATUT_ATTENTE_CLIENT);
        $this->em()->getRepository(Bat::class)->find($id)->setContactClient('Paul, 099 000 0000');
        $this->em()->flush();
        $jeton = $this->lienClient($id);

        $fiche = $this->ouvrir('commercial', "/dashboard/bat/$id");
        self::assertSame("http://localhost/bat/client/$jeton", $fiche->filter('#lien-client')->attr('value'));
        self::assertSame('243990000000', $fiche->filter('#whatsapp-client')->attr('value'));
        self::assertStringContainsString("/bat/client/$jeton", $fiche->filter('[data-bat-partage]')->attr('data-message'));

        $page = $this->pageClient($jeton);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
        self::assertStringContainsString('noindex', (string) $this->client->getResponse()->headers->get('X-Robots-Tag'));
        $contenu = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Les Moissonneurs', $contenu);
        self::assertStringNotContainsString('602/PF/026', $contenu, 'pas la facture');
        self::assertStringNotContainsString('@test.local', $contenu, 'pas les comptes internes');

        $image = $page->filter('figure img')->attr('src');
        $this->client->request('GET', $image);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/png');

        $this->client->submit($page->filter('form[action$="/valider"]')->form(['nom_client' => 'Pasteur Paul', 'signature' => 'data:image/png;base64,' . self::PNG]));
        $this->client->followRedirect();
        self::assertStringContainsString('votre accord est enregistré', (string) $this->client->getResponse()->getContent());

        $bat = $this->relire(Bat::class, $id);
        self::assertSame(Bat::STATUT_ATTENTE_COORDON, $bat->getStatut());
        self::assertSame('LIEN', $bat->getVisuel()->getAccordMode());
        self::assertSame('Pasteur Paul', $bat->getVisuel()->getAccordNom());
        self::assertNull($bat->getVisuel()->getLienJeton(), 'le lien ne sert qu\'une fois');
        self::assertContains('✅ Le client a validé le BAT en ligne', $this->titres('commercial'));
        self::assertContains('🧾 BAT à certifier', $this->titres('coordon'));

        $this->pageClient($jeton);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', $image);
        self::assertResponseStatusCodeSame(404);
    }

    public function testLeClientDemandeUneModificationDepuisLeLien(): void
    {
        $id = $this->jusqua(Bat::STATUT_ATTENTE_CLIENT);
        $page = $this->pageClient($this->lienClient($id));
        $this->client->submit($page->filter('form[action$="/modifier"]')->form(['nom_client' => 'Paul', 'motif' => 'Le logo est trop petit']));

        $bat = $this->relire(Bat::class, $id);
        self::assertSame(Bat::STATUT_EN_COURS, $bat->getStatut());
        self::assertSame('Paul : Le logo est trop petit', $bat->getMotifRejet());
        self::assertSame(2, $bat->getBrouillon()->getVersion());
        self::assertContains('↩️ Le client demande une modification', $this->titres('infographe'));
        self::assertContains('↩️ Le client demande une modification', $this->titres('commercial'));
    }

    public function testLeLienSeFermeDesQueLaFicheChange(): void
    {
        // Reprise par l'infographie : l'ancien lien ne montre plus rien
        $id = $this->jusqua(Bat::STATUT_ATTENTE_CLIENT);
        $jeton = $this->lienClient($id);
        $this->agir('infographe', $id, 'reprendre', ['motif' => 'Faute']);
        $this->pageClient($jeton);
        self::assertResponseStatusCodeSame(404);

        // Nouveau lien : l'ancien cesse de marcher
        $id = $this->jusqua(Bat::STATUT_ATTENTE_CLIENT);
        $ancien = $this->lienClient($id);
        $nouveau = $this->lienClient($id);
        self::assertNotSame($ancien, $nouveau);
        $this->pageClient($ancien);
        self::assertResponseStatusCodeSame(404);
        $page = $this->pageClient($nouveau);
        self::assertResponseIsSuccessful();

        // Signature sur place par le commercial : le lien est fermé, l'envoi du client refusé
        $form = $page->filter('form[action$="/valider"]')->form(['nom_client' => 'Paul', 'signature' => 'data:image/png;base64,' . self::PNG]);
        $this->accorder($id);
        $this->client->getCookieJar()->clear();
        $this->client->request('POST', $form->getUri(), $form->getValues());
        self::assertResponseStatusCodeSame(404);
        self::assertSame('SIGNATURE', $this->relire(Bat::class, $id)->getVisuel()->getAccordMode());

        // Lien expiré
        $id = $this->jusqua(Bat::STATUT_ATTENTE_CLIENT);
        $jeton = $this->lienClient($id);
        $this->em()->getConnection()->executeStatement('UPDATE bat_visuel SET lien_expire = :hier WHERE lien_jeton = :jeton', ['hier' => '2020-01-01 00:00:00', 'jeton' => $jeton]);
        $this->pageClient($jeton);
        self::assertResponseStatusCodeSame(404);

        $this->pageClient(str_repeat('A', 43));
        self::assertResponseStatusCodeSame(404);
    }

    public function testSeulLeCommercialEnvoieLeLienEtLeClientDoitSigner(): void
    {
        $id = $this->jusqua(Bat::STATUT_ATTENTE_CLIENT);
        foreach (['infographe', 'coordon', 'dg'] as $nom) {
            $this->agir($nom, $id, 'lien-client');
            self::assertNull($this->relire(Bat::class, $id)->getVisuel()->getLienJeton(), $nom);
        }
        $page = $this->pageClient($this->lienClient($id));
        $form = $page->filter('form[action$="/valider"]')->form(['nom_client' => 'Paul', 'signature' => 'data:image/png;base64,AAAA']);
        $this->client->submit($form);
        self::assertSame(Bat::STATUT_ATTENTE_CLIENT, $this->statut($id), 'signature illisible');
        $this->client->request('POST', $form->getUri(), ['nom_client' => 'Paul', 'signature' => 'data:image/png;base64,' . self::PNG, '_token' => 'faux']);
        self::assertSame(Bat::STATUT_ATTENTE_CLIENT, $this->statut($id), 'jeton de formulaire faux');
    }

    /** Digital 1 et Digital 2, sous-services du Numérique, comme en production. @return array{0: Service, 1: Service} */
    private function creerAteliers(): array
    {
        $numerique = $this->em()->getRepository(Service::class)->findOneBy(['nom' => 'Numérique']);
        $ateliers = [];
        foreach (['Digital 1' => 'digital1', 'Digital 2' => 'digital2'] as $nom => $agent) {
            $service = (new Service())->setNom($nom)->setFonctionBat(Service::BAT_IMPRESSION)->setParent($numerique);
            $this->em()->persist($service);
            $this->creerUtilisateur($agent . '@test.local', [])->setService($service);
            $ateliers[] = $service;
        }
        $this->em()->flush();
        $this->em()->clear();

        return $ateliers;
    }

    public function testLeCoordonConfieLImpressionAUnAtelierDuNumerique(): void
    {
        $id = $this->jusqua(Bat::STATUT_ATTENTE_COORDON);
        [$d1, $d2] = $this->creerAteliers();

        $page = $this->ouvrir('coordon', "/dashboard/bat/$id");
        self::assertSame(['', (string) $d1->getId(), (string) $d2->getId()], $page->filter('#atelier option')->each(static fn (Crawler $o) => $o->attr('value')));
        $this->agir('coordon', $id, 'valider');
        self::assertSame(Bat::STATUT_ATTENTE_COORDON, $this->statut($id), 'atelier obligatoire');
        $this->agir('coordon', $id, 'valider', ['atelier' => $d1->getId()]);
        $bat = $this->relire(Bat::class, $id);
        self::assertSame('Digital 1', $bat->getAtelier()->getNom());
        self::assertStringContainsString('impression : Digital 1', $bat->getSuivis()->last()->getAction());

        $this->agir('compta', $id, 'valider');
        self::assertSame(Bat::STATUT_ATTENTE_IMPRESSION, $this->statut($id));
        self::assertContains('🖨️ Bon pour impression', $this->titres('digital1'));
        self::assertContains('🖨️ Bon pour impression', $this->titres('digitale'), 'le Numérique est informé');
        self::assertNotContains('🖨️ Bon pour impression', $this->titres('digital2'));

        // Digital 2 ne voit pas la fiche ; le Numérique la voit sans pouvoir agir
        $this->ouvrir('digital2', "/dashboard/bat/$id");
        self::assertResponseStatusCodeSame(403);
        self::assertStringNotContainsString('Les Moissonneurs', (string) $this->ouvrir('digital2', '/dashboard/bat?filtre=tous')->html());
        self::assertCount(0, $this->ouvrir('digitale', "/dashboard/bat/$id")->filter('form[action$="/valider"]'));
        self::assertStringContainsString('Les Moissonneurs', $this->ouvrir('digitale', '/dashboard/bat?filtre=tous')->html());
        $this->agir('digitale', $id, 'valider');
        $this->agir('digitale', $id, 'renvoyer', ['motif' => 'Essai']);
        self::assertSame(Bat::STATUT_ATTENTE_IMPRESSION, $this->statut($id), 'Numérique : voir seulement');
        self::assertCount(1, $this->ouvrir('digital1', "/dashboard/bat/$id")->filter('form[action$="/valider"]'));
        self::assertStringContainsString('Digital 1', $this->ouvrir('dg', "/dashboard/bat/$id/imprimer")->filter('.campagne')->text());

        // Machine en panne : le coordonnateur confie la fiche à Digital 2
        $this->agir('digital1', $id, 'atelier', ['atelier' => $d2->getId()]);
        self::assertSame('Digital 1', $this->relire(Bat::class, $id)->getAtelier()->getNom(), 'réservé au coordonnateur');
        $this->agir('coordon', $id, 'atelier', ['atelier' => $d2->getId()]);
        self::assertSame('Digital 2', $this->relire(Bat::class, $id)->getAtelier()->getNom());
        self::assertContains('🖨️ Bon pour impression', $this->titres('digital2'));
        $this->ouvrir('digital1', "/dashboard/bat/$id");
        self::assertResponseStatusCodeSame(403);

        $this->agir('digital2', $id, 'valider');
        self::assertSame(Bat::STATUT_ATTENTE_LIVRAISON, $this->statut($id));
        self::assertCount(0, $this->ouvrir('coordon', "/dashboard/bat/$id")->filter('form[action$="/atelier"]'), 'imprimé : atelier figé');
    }

    public function testLAdministrateurRangeLesAteliersSousLeNumerique(): void
    {
        $repo = fn () => $this->em()->getRepository(Service::class);
        $numerique = $repo()->findOneBy(['nom' => 'Numérique']);
        $entretien = $repo()->findOneBy(['nom' => 'Entretien']);
        $infographie = $repo()->findOneBy(['nom' => 'Infographie']);

        $page = $this->ouvrir('admin', '/dashboard/bat/services');
        $this->client->submit($page->filter('.bat form')->form([
            'fonction[' . $entretien->getId() . ']' => Service::BAT_IMPRESSION,
            'parent[' . $entretien->getId() . ']'   => $numerique->getId(),
        ]));
        $this->em()->clear();
        self::assertSame($numerique->getId(), $repo()->find($entretien->getId())->getParent()?->getId());
        self::assertSame(['Entretien'], array_map(static fn (Service $s) => $s->getNom(), static::getContainer()->get(\App\Repository\ServiceRepository::class)->ateliersImpression()));

        // Un seul niveau : le Numérique, qui a un sous-service, ne peut pas être rattaché à son tour
        $page = $this->ouvrir('admin', '/dashboard/bat/services');
        $this->client->submit($page->filter('.bat form')->form([
            'parent[' . $entretien->getId() . ']' => $numerique->getId(),
            'parent[' . $numerique->getId() . ']' => $infographie->getId(),
        ]));
        $this->em()->clear();
        self::assertNull($repo()->find($numerique->getId())->getParent());
    }
}
