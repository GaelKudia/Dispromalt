<?php

namespace App\Tests\Integration\Service;

use App\Entity\Agent;
use App\Entity\Service;
use App\Service\Presence\ImportAgents;
use App\Tests\Integration\OutilsBaseDeDonnees;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Import Excel des agents : création, mise à jour par matricule, tout-ou-rien.
 */
class ImportAgentsDbTest extends KernelTestCase
{
    use OutilsBaseDeDonnees;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->preparerBase();
    }

    private function import(): ImportAgents
    {
        return static::getContainer()->get(ImportAgents::class);
    }

    /** @return Agent[] indexés par matricule */
    private function agents(): array
    {
        $this->em()->clear();
        $index = [];
        foreach ($this->em()->getRepository(Agent::class)->findAll() as $a) {
            $index[$a->getMatricule()] = $a;
        }

        return $index;
    }

    public function testCreationAvecEntetesAccentuesEtService(): void
    {
        $this->em()->persist((new Service())->setNom('Comptabilité'));
        $this->em()->flush();

        $rapport = $this->import()->importerLignes([
            ['NOM', 'Matricule', 'Fonction', 'Département', 'Mode'],
            ['AGENT UN', '001', 'COMPTABLE', 'comptabilite', ''],
            ['AGENT DEUX', '002', 'GARDIEN', 'Gardiens', 'Guérite'],
            ['', '', '', '', ''],
            ['AGENT TROIS', '003', '', '', 'site distant'],
        ]);

        self::assertSame(3, $rapport['crees']);
        self::assertSame([], $rapport['erreurs']);
        self::assertCount(1, $rapport['avertissements'], 'Le département « Gardiens » n\'existe pas');

        $agents = $this->agents();
        self::assertSame('Comptabilité', $agents['001']->getService()?->getNom());
        self::assertSame(Agent::MODE_SMARTPHONE, $agents['001']->getModePointage());
        self::assertSame(Agent::MODE_GUERITE, $agents['002']->getModePointage());
        self::assertNull($agents['002']->getService());
        self::assertSame(Agent::MODE_MANUEL, $agents['003']->getModePointage());
    }

    public function testMiseAJourParMatriculeSansEcraserLeModeSiVide(): void
    {
        $agent = (new Agent('ANCIEN NOM', '001'))->setModePointage(Agent::MODE_GUERITE);
        $this->em()->persist($agent);
        $this->em()->flush();

        $rapport = $this->import()->importerLignes([
            ['Nom', 'Matricule', 'Mode'],
            ['NOUVEAU NOM', '001', ''],
        ]);

        self::assertSame(0, $rapport['crees']);
        self::assertSame(1, $rapport['misAJour']);
        self::assertSame('NOUVEAU NOM', $this->agents()['001']->getNom());
        self::assertSame(Agent::MODE_GUERITE, $this->agents()['001']->getModePointage());
    }

    public function testUneLigneEnErreurAnnuleToutLImport(): void
    {
        $rapport = $this->import()->importerLignes([
            ['Nom', 'Matricule', 'Mode'],
            ['AGENT UN', '001', 'smartphone'],
            ['AGENT DEUX', '001', 'smartphone'],
            ['', '003', ''],
            ['AGENT QUATRE', '004', 'vélo'],
        ]);

        self::assertCount(3, $rapport['erreurs']);
        self::assertStringContainsString('Ligne 3', $rapport['erreurs'][0]);
        self::assertSame([], $this->agents(), 'Rien n\'est enregistré');
    }

    public function testColonnesObligatoiresAbsentes(): void
    {
        $rapport = $this->import()->importerLignes([['Prénom', 'Poste'], ['X', 'Y']]);

        self::assertNotEmpty($rapport['erreurs']);
    }

    public function testFichierXlsxReelEtMatriculeAZerosConserve(): void
    {
        $classeur = $this->import()->modele();
        $feuille = $classeur->getActiveSheet();
        $feuille->setCellValueExplicit('B2', '007', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $chemin = tempnam(sys_get_temp_dir(), 'agents') . '.xlsx';
        (new Xlsx($classeur))->save($chemin);

        try {
            $rapport = $this->import()->importerFichier($chemin, 'agents.xlsx');
        } finally {
            @unlink($chemin);
        }

        self::assertSame(1, $rapport['crees'], implode(' / ', $rapport['erreurs']));
        self::assertArrayHasKey('007', $this->agents());
    }

    public function testExtensionRefusee(): void
    {
        $rapport = $this->import()->importerFichier(__FILE__, 'agents.php');

        self::assertNotEmpty($rapport['erreurs']);
    }

    public function testSalairesDansTousLesFormatsCourants(): void
    {
        $rapport = $this->import()->importerLignes([
            ['Nom', 'Matricule', 'Salaire (USD)'],
            ['A', '1', '150'],
            ['B', '2', '1,500'],
            ['C', '3', '1 234,50'],
            ['D', '4', '1,234.50 $'],
            ['E', '5', ''],
        ]);

        self::assertSame([], $rapport['erreurs']);
        $agents = $this->agents();
        self::assertSame('150.00', $agents['1']->getSalaireMensuel());
        self::assertSame('1500.00', $agents['2']->getSalaireMensuel(), '« 1,500 » = mille cinq cents');
        self::assertSame('1234.50', $agents['3']->getSalaireMensuel());
        self::assertSame('1234.50', $agents['4']->getSalaireMensuel());
        self::assertNull($agents['5']->getSalaireMensuel());
    }

    public function testSalaireInvalideRefuse(): void
    {
        $rapport = $this->import()->importerLignes([['Nom', 'Matricule', 'Salaire'], ['A', '1', 'beaucoup'], ['B', '2', '-10']]);

        self::assertCount(2, $rapport['erreurs']);
    }
}
