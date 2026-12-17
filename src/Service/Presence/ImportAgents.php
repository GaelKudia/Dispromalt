<?php

declare(strict_types=1);

namespace App\Service\Presence;

use App\Entity\Agent;
use App\Entity\Service;
use App\Repository\AgentRepository;
use App\Repository\ServiceRepository;
use Doctrine\ORM\EntityManagerInterface;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/**
 * Import de la liste des agents depuis un fichier Excel (.xlsx) ou CSV.
 *
 * Première ligne = en-têtes, reconnus sans tenir compte des accents ni de la casse :
 *   Nom (obligatoire), Matricule (obligatoire), Fonction, Département (ou Service), Mode, Salaire (USD).
 * Le matricule identifie l'agent : existant → mis à jour, inconnu → créé.
 * Le département est rattaché au service de l'application portant le même nom, s'il existe.
 * Mode : « smartphone », « guérite » ou « manuel » (site distant) ; vide → smartphone à la création,
 * inchangé à la mise à jour.
 *
 * Tout le fichier est importé, ou rien en cas d'erreur sur une ligne.
 */
class ImportAgents
{
    public const TAILLE_MAX_OCTETS = 2 * 1024 * 1024;
    public const LIGNES_MAX = 1000;

    private const COLONNES = [
        'nom'        => 'nom',
        'nomcomplet' => 'nom',
        'agent'      => 'nom',
        'matricule'  => 'matricule',
        'fonction'   => 'fonction',
        'poste'      => 'fonction',
        'departement'=> 'service',
        'dept'       => 'service',
        'service'    => 'service',
        'salaire'    => 'salaire',
        'salairemensuel' => 'salaire',
        'salaireusd' => 'salaire',
        'salairemensuelusd' => 'salaire',
        'mode'       => 'mode',
        'modedepointage' => 'mode',
    ];

    private const MODES = [
        'smartphone'   => Agent::MODE_SMARTPHONE,
        'telephone'    => Agent::MODE_SMARTPHONE,
        'qr'           => Agent::MODE_SMARTPHONE,
        'guerite'      => Agent::MODE_GUERITE,
        'manuel'       => Agent::MODE_MANUEL,
        'sitedistant'  => Agent::MODE_MANUEL,
        'distant'      => Agent::MODE_MANUEL,
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AgentRepository $agents,
        private readonly ServiceRepository $services,
    ) {
    }

    /** Clé de comparaison : minuscules, sans accents, espaces ni ponctuation. */
    public static function normaliser(string $texte): string
    {
        $texte = mb_strtolower(trim($texte));
        $texte = strtr($texte, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'â' => 'a', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ù' => 'u', 'û' => 'u', 'ç' => 'c']);

        return (string) preg_replace('/[^a-z0-9]/', '', $texte);
    }

    /**
     * Lit un fichier et l'importe.
     *
     * @return array{crees: int, misAJour: int, erreurs: list<string>, avertissements: list<string>}
     */
    public function importerFichier(string $chemin, string $nomOriginal): array
    {
        $extension = strtolower(pathinfo($nomOriginal, PATHINFO_EXTENSION));
        if (!in_array($extension, ['xlsx', 'csv'], true)) {
            return self::rapport(erreurs: ['Format non pris en charge : envoyez un fichier .xlsx ou .csv.']);
        }
        if (!is_file($chemin) || filesize($chemin) > self::TAILLE_MAX_OCTETS) {
            return self::rapport(erreurs: ['Fichier absent ou trop volumineux (2 Mo maximum).']);
        }

        try {
            $lecteur = IOFactory::createReader($extension === 'csv' ? 'Csv' : 'Xlsx');
            $lecteur->setReadDataOnly(true);
            $classeur = $lecteur->load($chemin);
        } catch (\Throwable) {
            return self::rapport(erreurs: ['Le fichier n\'a pas pu être lu. Vérifiez qu\'il s\'agit bien d\'un classeur Excel ou d\'un CSV.']);
        }

        return $this->importerLignes($classeur->getActiveSheet()->toArray(null, true, true, false));
    }

    /**
     * @param list<list<mixed>> $lignes première ligne = en-têtes
     *
     * @return array{crees: int, misAJour: int, erreurs: list<string>, avertissements: list<string>}
     */
    public function importerLignes(array $lignes): array
    {
        if (count($lignes) < 2) {
            return self::rapport(erreurs: ['Le fichier ne contient aucune ligne d\'agent sous les en-têtes.']);
        }
        if (count($lignes) - 1 > self::LIGNES_MAX) {
            return self::rapport(erreurs: [sprintf('Trop de lignes (%d maximum).', self::LIGNES_MAX)]);
        }

        // Repérage des colonnes
        $positions = [];
        foreach (array_values($lignes[0]) as $i => $entete) {
            $cle = self::COLONNES[self::normaliser((string) $entete)] ?? null;
            if ($cle !== null && !isset($positions[$cle])) {
                $positions[$cle] = $i;
            }
        }
        if (!isset($positions['nom'], $positions['matricule'])) {
            return self::rapport(erreurs: ['Colonnes « Nom » et « Matricule » introuvables sur la première ligne.']);
        }

        $servicesParNom = [];
        foreach ($this->services->findAll() as $s) {
            $servicesParNom[self::normaliser((string) $s->getNom())] = $s;
        }

        $existants = [];
        foreach ($this->agents->findAll() as $a) {
            $existants[$a->getMatricule()] = $a;
        }

        $erreurs = [];
        $avertissements = [];
        $vus = [];
        $aEnregistrer = [];
        $crees = 0;
        $misAJour = 0;

        foreach (array_slice($lignes, 1) as $index => $ligne) {
            $ligne    = array_values($ligne);
            $numero   = $index + 2; // numéro de ligne dans le fichier
            $valeur   = static fn (string $cle): string => isset($positions[$cle]) ? trim((string) ($ligne[$positions[$cle]] ?? '')) : '';
            $nom      = $valeur('nom');
            $matricule = $valeur('matricule');

            if ($nom === '' && $matricule === '') {
                continue; // ligne vide
            }
            if ($nom === '' || $matricule === '') {
                $erreurs[] = sprintf('Ligne %d : nom et matricule sont obligatoires.', $numero);
                continue;
            }
            if (mb_strlen($nom) > 150 || mb_strlen($matricule) > 30) {
                $erreurs[] = sprintf('Ligne %d : nom (150 caractères max.) ou matricule (30 max.) trop long.', $numero);
                continue;
            }
            if (isset($vus[$matricule])) {
                $erreurs[] = sprintf('Ligne %d : le matricule %s figure déjà ligne %d.', $numero, $matricule, $vus[$matricule]);
                continue;
            }
            $vus[$matricule] = $numero;

            $mode = null;
            if ($valeur('mode') !== '') {
                $mode = self::MODES[self::normaliser($valeur('mode'))] ?? null;
                if ($mode === null) {
                    $erreurs[] = sprintf('Ligne %d : mode « %s » inconnu (smartphone, guérite ou manuel).', $numero, $valeur('mode'));
                    continue;
                }
            }

            $service = null;
            if ($valeur('service') !== '') {
                $service = $servicesParNom[self::normaliser($valeur('service'))] ?? null;
                if ($service === null) {
                    $avertissements[] = sprintf('Ligne %d : département « %s » inconnu dans l\'application, agent importé sans service.', $numero, $valeur('service'));
                }
            }

            $salaire = null;
            if ($valeur('salaire') !== '') {
                $brut = str_replace([' ', "\u{a0}", '$', 'USD', 'usd'], '', $valeur('salaire'));
                // « 1,500 » ou « 1,234,567.50 » : virgules = milliers ; « 1500,50 » : virgule décimale.
                if (preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $brut)) {
                    $brut = str_replace(',', '', $brut);
                } elseif (str_contains($brut, ',') && !str_contains($brut, '.')) {
                    $brut = str_replace(',', '.', $brut);
                }
                if (!is_numeric($brut) || (float) $brut < 0 || (float) $brut >= 100000000) {
                    $erreurs[] = sprintf('Ligne %d : salaire « %s » invalide.', $numero, $valeur('salaire'));
                    continue;
                }
                $salaire = $brut;
            }

            $fonction = $valeur('fonction');
            $aEnregistrer[] = [$existants[$matricule] ?? null, $nom, $matricule, $fonction !== '' ? mb_substr($fonction, 0, 100) : null, $service, $mode, $salaire];
        }

        if ($erreurs !== []) {
            return self::rapport(erreurs: $erreurs, avertissements: $avertissements);
        }

        foreach ($aEnregistrer as [$agent, $nom, $matricule, $fonction, $service, $mode, $salaire]) {
            /** @var Agent|null $agent */
            /** @var Service|null $service */
            if ($agent === null) {
                $agent = new Agent($nom, $matricule);
                $this->em->persist($agent);
                ++$crees;
            } else {
                $agent->setNom($nom);
                ++$misAJour;
            }
            if ($fonction !== null) {
                $agent->setFonction($fonction);
            }
            if ($service !== null) {
                $agent->setService($service);
            }
            if ($mode !== null) {
                $agent->setModePointage($mode);
            }
            if ($salaire !== null) {
                $agent->setSalaireMensuel($salaire);
            }
        }
        $this->em->flush();

        return self::rapport($crees, $misAJour, [], $avertissements);
    }

    /**
     * @param list<string> $erreurs
     * @param list<string> $avertissements
     *
     * @return array{crees: int, misAJour: int, erreurs: list<string>, avertissements: list<string>}
     */
    private static function rapport(int $crees = 0, int $misAJour = 0, array $erreurs = [], array $avertissements = []): array
    {
        return ['crees' => $crees, 'misAJour' => $misAJour, 'erreurs' => $erreurs, 'avertissements' => $avertissements];
    }

    /** Classeur modèle à remplir (en-têtes + une ligne d'exemple fictive). */
    public function modele(): Spreadsheet
    {
        $classeur = new Spreadsheet();
        $feuille  = $classeur->getActiveSheet();
        $feuille->setTitle('Agents');
        $feuille->fromArray([
            ['Nom', 'Matricule', 'Fonction', 'Département', 'Mode', 'Salaire (USD)'],
            ['NOM POSTNOM PRÉNOM', '001', 'COMPTABLE', 'Comptabilité', 'smartphone', ''],
        ]);
        foreach (['A' => 32, 'B' => 12, 'C' => 24, 'D' => 28, 'E' => 14, 'F' => 16] as $col => $largeur) {
            $feuille->getColumnDimension($col)->setWidth($largeur);
        }
        $feuille->getStyle('A1:F1')->getFont()->setBold(true);

        return $classeur;
    }
}
