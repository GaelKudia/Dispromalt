<?php

namespace App\Tests\Integration\Controller;

use App\Entity\Demande;
use App\Entity\Devis;
use App\Entity\MouvementCaisse;
use App\Entity\Notification;
use App\Entity\Service;
use App\Entity\SuiviDevis;
use App\Entity\User;
use App\Tests\Integration\OutilsBaseDeDonnees;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Circuit de validation (voir .claude/skills/circuit-validation/SKILL.md) :
 *  - devis    : agent → chef de service → coordonnateur → comptabilité ;
 *  - demandes : agent → chef de service → comptabilité → stock (coordonnateur informé).
 */
class CircuitValidationTest extends WebTestCase
{
    use OutilsBaseDeDonnees;

    private const COMPTA = ['circuit_complet', 'bon_caisse', 'decaisser_direct', 'rejeter_devis'];

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->preparerBase();

        $service = (new Service())->setNom('Infographie');
        $this->em()->persist($service);
        $this->creerUtilisateur('agent@test.local', [])->setService($service);
        $this->creerUtilisateur('chef@test.local', [])->setService($service)->setIsChefService(true);
        $this->creerUtilisateur('coordon@test.local', ['ROLE_COORDON']);
        $this->creerUtilisateur('compta@test.local', ['ROLE_COMPTA', 'ROLE_CHEF_COMPTA']);
        $this->creerUtilisateur('caisse@test.local', ['ROLE_CAISSIER']);
        // La caisse ne paie que si elle a de quoi
        $this->em()->persist((new MouvementCaisse())->setType(MouvementCaisse::TYPE_ENTREE)->setMontant('10000')
            ->setDevise(MouvementCaisse::DEVISE_USD)->setProvenance('Fonds de caisse')->setDateMouvement(new \DateTime()));
        $this->em()->flush();
    }

    private function utilisateur(string $nom): User
    {
        return $this->em()->getRepository(User::class)->findOneBy(['email' => $nom . '@test.local']);
    }

    private function poster(string $nom, string $url, array $donnees = []): void
    {
        $this->client->loginUser($this->utilisateur($nom));
        $this->client->request('POST', $url, $donnees);
    }

    private function page(string $nom): string
    {
        $this->client->loginUser($this->utilisateur($nom));
        $this->client->request('GET', '/dashboard');
        self::assertResponseIsSuccessful();

        return (string) $this->client->getResponse()->getContent();
    }

    private function creerDevis(string $statut, string $date = 'now', string $entete = 'DEVISESSAI'): int
    {
        $devis = (new Devis())->setEntete($entete)->setDescription($entete)->setMontant(150)
            ->setCreatedBy('agent@test.local')->setUser($this->utilisateur('agent'))
            ->setCreatedAt(new \DateTime($date))->setStatut($statut);
        $this->em()->persist($devis);
        $this->em()->flush();

        return $devis->getId();
    }

    private function creerDemande(string $statut): int
    {
        $demande = (new Demande())->setDepartement('Infographie')->setMateriel('Colle')->setQuantite(1)
            ->setStatut($statut)->setCreatedAt(new \DateTime())->setDemandeur($this->utilisateur('agent'))
            ->setArticle($this->creerArticle('Colle', ['Standard' => 5]));
        $this->em()->persist($demande);
        $this->em()->flush();

        return $demande->getId();
    }

    /** @return Notification[] */
    private function notifications(string $nom): array
    {
        $this->em()->clear();

        return $this->em()->getRepository(Notification::class)->findBy(['user' => $this->utilisateur($nom)]);
    }

    private function statut(string $classe, int $id): string
    {
        return $this->relire($classe, $id)->getStatut();
    }

    public function testUnDevisSuitToutesLesEtapesEtGardeLeNomDesValideurs(): void
    {
        $this->client->loginUser($this->utilisateur('agent'));
        $page = $this->client->request('GET', '/dashboard/devis/nouveau');
        $form = $page->filter('form[name=devis]')->form([
            'devis[entete]' => 'DEVISESSAI', 'devis[description]' => 'Travaux', 'devis[montant]' => '150',
            'devis[delaiJours]' => '10', 'devis[devise]' => 'USD',
        ]);
        $this->client->submit($form);
        $this->client->request('POST', '/dashboard/devis/apercu');
        $id = $this->em()->getRepository(Devis::class)->findOneBy([])->getId();

        self::assertSame(Devis::STATUT_ATTENTE_CHEF, $this->statut(Devis::class, $id));
        self::assertStringNotContainsString('DEVISESSAI', $this->page('compta'));
        self::assertSame([], $this->notifications('compta'));
        self::assertCount(1, $this->notifications('chef'));

        $this->poster('chef', "/dashboard/chef-service/valider-devis/$id");
        self::assertSame(Devis::STATUT_VALIDE_CHEF, $this->statut(Devis::class, $id));
        self::assertStringNotContainsString('DEVISESSAI', $this->page('compta'));
        self::assertSame([], $this->notifications('compta'));

        $this->poster('coordon', "/dashboard/coordonnateur/valider-devis/$id");
        self::assertSame(Devis::STATUT_ATTENTE_COMPTA, $this->statut(Devis::class, $id));
        self::assertStringContainsString('DEVISESSAI', $this->page('compta'));

        $suivis = $this->em()->getRepository(SuiviDevis::class)->findBy(['devis' => $id], ['id' => 'ASC']);
        self::assertSame([
            [Devis::STATUT_ATTENTE_CHEF, 'agent@test.local'],
            [Devis::STATUT_VALIDE_CHEF, 'chef@test.local'],
            [Devis::STATUT_ATTENTE_COMPTA, 'coordon@test.local'],
        ], array_map(static fn (SuiviDevis $s) => [$s->getStatut(), $s->getParIdentifiant()], $suivis));
        self::assertStringContainsString('Validé par le chef de service — chef@test.local', $this->page('agent'));
    }

    #[DataProvider('statutsAvantCompta')]
    public function testLaComptaEtLaCaisseNePeuventPasForcerUnDevis(string $statut): void
    {
        $id = $this->creerDevis($statut);

        foreach (self::COMPTA as $choix) {
            $this->poster('compta', "/dashboard/compta/devis/aiguiller/$id", ['choix_procedure' => $choix]);
        }
        $this->poster('compta', "/dashboard/devis/valider-chef/$id");
        $this->poster('compta', "/dashboard/devis/decaisser-compta/$id");
        $this->poster('caisse', "/dashboard/devis/decaisser-caisse/$id");

        self::assertSame($statut, $this->statut(Devis::class, $id));
    }

    public static function statutsAvantCompta(): array
    {
        return [[Devis::STATUT_ATTENTE_CHEF], [Devis::STATUT_VALIDE_CHEF]];
    }

    public function testLaComptaDecideDeChaqueDevisAvantLaCaisse(): void
    {
        $ancien = $this->creerDevis(Devis::STATUT_ATTENTE_CHEF, '-40 days');
        $this->creerDevis(Devis::STATUT_ATTENTE_DIR, 'now', 'PLUSRECENT');

        $this->poster('chef', "/dashboard/chef-service/valider-devis/$ancien");
        self::assertStringNotContainsString('DEVISESSAI', $this->page('compta'));
        self::assertStringNotContainsString('DEVISESSAI', $this->page('caisse'));

        $this->poster('coordon', "/dashboard/coordonnateur/valider-devis/$ancien");
        self::assertSame(Devis::STATUT_ATTENTE_COMPTA, $this->statut(Devis::class, $ancien));
        self::assertStringNotContainsString('DEVISESSAI', $this->page('caisse'), 'La caisse ne reçoit rien avant la décision de la compta');

        $this->page('compta');
        $premiere = $this->client->getCrawler()->filter('#devis-pane tbody tr')->first();
        self::assertSame(self::COMPTA, array_merge(
            $premiere->filter('input[name="choix_procedure"]')->each(fn ($i) => $i->attr('value')),
            $premiere->filter('.decision-item.is-danger')->count() === 1 ? ['rejeter_devis'] : []
        ), 'Le devis à décider est en tête, avec ses quatre choix');

        self::assertSame('1', trim($this->client->getCrawler()->filter('#devis-tab .badge')->text()));

        $this->poster('compta', "/dashboard/compta/devis/aiguiller/$ancien", ['choix_procedure' => 'bon_caisse']);
        self::assertSame(Devis::STATUT_ATTENTE_CAISSE, $this->statut(Devis::class, $ancien));
        self::assertStringContainsString('DEVISESSAI', $this->page('caisse'));
    }

    public function testLeCoordonnateurNePeutPasSauterLeChefDeService(): void
    {
        $id = $this->creerDevis(Devis::STATUT_ATTENTE_CHEF);
        $this->poster('coordon', "/dashboard/coordonnateur/valider-devis/$id");

        self::assertSame(Devis::STATUT_ATTENTE_CHEF, $this->statut(Devis::class, $id));
    }

    #[DataProvider('etapesEnAttente')]
    public function testUnDevisAncienResteVisiblePourCeluiQuiDoitAgir(string $statut, string $qui): void
    {
        $this->creerDevis($statut, '-40 days', 'VIEUXDEVIS');
        $this->page($qui);

        self::assertSelectorTextContains('#devis-a-valider', 'VIEUXDEVIS');
        self::assertSelectorTextNotContains('#devis-historique', 'VIEUXDEVIS');
    }

    public static function etapesEnAttente(): array
    {
        return [
            'chef'    => [Devis::STATUT_ATTENTE_CHEF, 'chef'],
            'coordon' => [Devis::STATUT_VALIDE_CHEF, 'coordon'],
            'caisse'  => [Devis::STATUT_ATTENTE_CAISSE, 'caisse'],
        ];
    }

    public function testUnDevisTraitePasseDansLHistorique(): void
    {
        $id = $this->creerDevis(Devis::STATUT_VALIDE_CHEF);
        $this->poster('coordon', "/dashboard/coordonnateur/valider-devis/$id");
        $this->page('coordon');

        self::assertSelectorTextNotContains('#devis-a-valider', 'DEVISESSAI');
        self::assertSelectorTextContains('#devis-historique', 'DEVISESSAI');
    }

    #[DataProvider('decaissements')]
    public function testLAgentEstNotifieDuDecaissementAvecLeBonLieu(string $statut, string $qui, string $url, array $donnees, string $lieu): void
    {
        $id = $this->creerDevis($statut);
        $this->poster($qui, sprintf($url, $id), $donnees);

        self::assertSame(Devis::STATUT_DECAISSE, $this->statut(Devis::class, $id));
        $notifications = $this->notifications('agent');
        self::assertCount(1, $notifications);
        self::assertStringContainsString('décaissé', $notifications[0]->getTitle());
        self::assertStringContainsString('150,00 USD', $notifications[0]->getMessage());
        self::assertStringEndsWith('à la ' . $lieu . '.', $notifications[0]->getMessage());
    }

    public static function decaissements(): array
    {
        return [
            'caisse' => [Devis::STATUT_ATTENTE_CAISSE, 'caisse', '/dashboard/devis/decaisser-caisse/%d', [], 'caisse'],
            'compta' => [Devis::STATUT_ATTENTE_DECAISSEMENT, 'compta', '/dashboard/devis/decaisser-compta/%d', [], 'comptabilité'],
            'direct' => [Devis::STATUT_ATTENTE_COMPTA, 'compta', '/dashboard/compta/devis/aiguiller/%d', ['choix_procedure' => 'decaisser_direct'], 'comptabilité'],
        ];
    }

    public function testUneDemandePasseParLeChefPuisLaComptaEtLeCoordonnateurEstInforme(): void
    {
        $id  = $this->creerDemande('En attente');
        $url = "/dashboard/compta/valider/$id";

        self::assertStringNotContainsString($url . '"', $this->page('compta'), 'invisible avant le chef');
        $this->poster('compta', $url);
        self::assertSame('En attente', $this->statut(Demande::class, $id));

        $this->poster('chef', "/dashboard/chef-service/traiter/$id", ['action' => 'valider']);
        self::assertSame('Validé Chef', $this->statut(Demande::class, $id));
        self::assertCount(1, $this->notifications('compta'));
        self::assertStringContainsString('pour information', $this->notifications('coordon')[0]->getTitle());

        self::assertStringContainsString($url . '"', $this->page('compta'));
        $this->poster('compta', $url);
        self::assertSame('Validé Compta', $this->statut(Demande::class, $id));

        $this->poster('chef', "/dashboard/chef-service/traiter/$id", ['action' => 'valider']);
        self::assertSame('Validé Compta', $this->statut(Demande::class, $id), 'le chef ne peut pas revenir en arrière');
    }

    public function testUneAncienneDemandeValideeParLeCoordonnateurNEstPasBloquee(): void
    {
        $id = $this->creerDemande('Validé Coordon');
        $this->poster('compta', "/dashboard/compta/valider/$id");

        self::assertSame('Validé Compta', $this->statut(Demande::class, $id));
    }

    public function testLeDevisDUnChefDeServicePartDirectementAuCoordonnateur(): void
    {
        $this->client->loginUser($this->utilisateur('chef'));
        $form = $this->client->request('GET', '/dashboard/devis/nouveau')->filter('form[name=devis]')->form([
            'devis[entete]' => 'DEVISCHEF', 'devis[description]' => 'DEVISCHEF', 'devis[montant]' => '1', 'devis[delaiJours]' => '1',
        ]);
        $this->client->submit($form);
        $this->client->request('POST', '/dashboard/devis/apercu');
        $id = $this->em()->getRepository(Devis::class)->findOneBy([])->getId();

        self::assertSame(Devis::STATUT_VALIDE_CHEF, $this->statut(Devis::class, $id));
        self::assertStringContainsString('émis par un chef de service', $this->notifications('coordon')[0]->getMessage());
        self::assertSame([], $this->notifications('compta'));
        $this->page('coordon');
        self::assertSelectorTextContains('#devis-a-valider', 'DEVISCHEF');
        self::assertStringNotContainsString('DEVISCHEF', $this->page('compta'));
    }

    public function testLeChefRejetteUnDevisAvecUnMotifObligatoire(): void
    {
        $id  = $this->creerDevis(Devis::STATUT_ATTENTE_CHEF);
        $url = "/dashboard/chef-service/rejeter-devis/$id";

        $this->poster('agent', $url, ['motif_rejet' => 'x']);
        self::assertResponseStatusCodeSame(403);
        $this->poster('chef', $url, ['motif_rejet' => '   ']);
        self::assertSame(Devis::STATUT_ATTENTE_CHEF, $this->statut(Devis::class, $id), 'motif vide refusé');

        $this->poster('chef', $url, ['motif_rejet' => 'Montant trop élevé']);
        self::assertSame(Devis::STATUT_REJETE, $this->statut(Devis::class, $id));
        self::assertStringEndsWith('Motif : Montant trop élevé', $this->notifications('agent')[0]->getMessage());
        self::assertStringContainsString('Montant trop élevé', $this->page('agent'));
    }

    public function testLeChefNePeutPasRejeterUnDevisDejaTransmisNiCeluiDUnAutreService(): void
    {
        $id = $this->creerDevis(Devis::STATUT_ATTENTE_COMPTA);
        $this->poster('chef', "/dashboard/chef-service/rejeter-devis/$id", ['motif_rejet' => 'x']);
        self::assertSame(Devis::STATUT_ATTENTE_COMPTA, $this->statut(Devis::class, $id));

        $id    = $this->creerDevis(Devis::STATUT_ATTENTE_CHEF);
        $autre = (new Service())->setNom('Atelier');
        $this->em()->persist($autre);
        $this->creerUtilisateur('autrechef@test.local', [])->setService($autre)->setIsChefService(true);
        $this->em()->flush();
        $this->poster('autrechef', "/dashboard/chef-service/rejeter-devis/$id", ['motif_rejet' => 'x']);
        self::assertSame(Devis::STATUT_ATTENTE_CHEF, $this->statut(Devis::class, $id));
    }

    #[DataProvider('rejetsAvecMotif')]
    public function testLeMotifSaisiParLaComptaOuLaCaisseEstConserve(string $statut, string $qui, string $url): void
    {
        $id = $this->creerDevis($statut);
        $this->poster($qui, sprintf($url, $id), ['choix_procedure' => 'rejeter_devis', 'motif_rejet' => 'Pièce manquante']);

        self::assertSame(Devis::STATUT_REJETE, $this->statut(Devis::class, $id));
        self::assertStringEndsWith('Motif : Pièce manquante', $this->notifications('agent')[0]->getMessage());
    }

    public static function rejetsAvecMotif(): array
    {
        return [
            'compta' => [Devis::STATUT_ATTENTE_COMPTA, 'compta', '/dashboard/compta/devis/aiguiller/%d'],
            'caisse' => [Devis::STATUT_ATTENTE_CAISSE, 'caisse', '/caisse/devis/rejeter/%d'],
        ];
    }

    public function testUnAgentSansServiceNePeutEnvoyerNiDevisNiDemande(): void
    {
        $this->creerArticle('Colle', [], 5);
        $this->client->loginUser($this->utilisateur('agent'));
        $form = $this->client->request('GET', '/dashboard/devis/nouveau')->filter('form[name=devis]')->form([
            'devis[entete]' => 'X', 'devis[description]' => 'X', 'devis[montant]' => '1', 'devis[delaiJours]' => '1',
        ]);
        $this->client->submit($form);
        $demande = $this->client->request('GET', '/dashboard')->filter('form[name=demande]')->form([
            'demande[materiel]' => 'Colle', 'demande[quantite]' => '1',
        ]);

        // Le rattachement est retiré alors que l'agent a déjà les deux formulaires sous les yeux.
        $this->utilisateur('agent')->setService(null);
        $this->em()->flush();
        $this->client->loginUser($this->utilisateur('agent'));

        $envois = [
            fn () => $this->client->request('GET', '/dashboard/devis/nouveau'),
            fn () => $this->client->request('POST', '/dashboard/devis/apercu'),
            fn () => $this->client->submit($demande),
        ];
        foreach ($envois as $envoi) {
            $envoi();
            self::assertResponseRedirects('/dashboard');
            $this->client->followRedirect();
            self::assertSelectorTextContains('body', 'rattaché à aucun service');
        }
        self::assertSame(0, $this->em()->getRepository(Devis::class)->count([]));
        self::assertSame(0, $this->em()->getRepository(Demande::class)->count([]));
    }

    public function testLeChefVoitLesDevisLesPlusRecentsEnPremier(): void
    {
        $this->creerDevis(Devis::STATUT_ATTENTE_CHEF, '-30 days', 'ANCIEN');
        $this->creerDevis(Devis::STATUT_ATTENTE_CHEF, 'now', 'RECENT');
        $this->page('chef');
        self::assertSelectorTextContains('#devis-a-valider tbody tr:first-child', 'RECENT');
    }

    #[DataProvider('nomsDeServiceRefuses')]
    public function testDeuxServicesNePeuventPasPorterLeMemeNom(string $nom, string $message): void
    {
        $this->creerUtilisateur('admin@test.local', ['ROLE_ADMIN']);
        $this->client->loginUser($this->utilisateur('admin'));
        foreach ([$nom => 1, 'Atelier' => 2] as $saisie => $attendus) {
            $form = $this->client->request('GET', '/admin')->filter('form[name=service]')->form(['service[nom]' => $saisie]);
            $this->client->submit($form);
            $this->client->followRedirect();
            self::assertSelectorTextContains('body', $attendus === 1 ? $message : 'Le service a été créé');
            self::assertSame($attendus, $this->em()->getRepository(Service::class)->count([]));
        }
    }

    public static function nomsDeServiceRefuses(): array
    {
        return [
            'identique'       => ['Infographie', 'Un service porte déjà ce nom'],
            'casse et espace' => [' infographie ', 'Un service porte déjà ce nom'],
            'vide'            => ['', 'Indiquez le nom du service'],
        ];
    }

    public function testLAgentEstPrevenuSiSonServiceNAPasDeChef(): void
    {
        $this->utilisateur('chef')->setIsChefService(false);
        $this->em()->flush();

        $this->client->loginUser($this->utilisateur('agent'));
        $form = $this->client->request('GET', '/dashboard/devis/nouveau')->filter('form[name=devis]')->form([
            'devis[entete]' => 'X', 'devis[description]' => 'X', 'devis[montant]' => '1', 'devis[delaiJours]' => '1',
        ]);
        $this->client->submit($form);
        $this->client->request('POST', '/dashboard/devis/apercu');
        $this->client->followRedirect();

        self::assertSelectorTextContains('body', 'Aucun chef de service actif');
    }
}
