<?php

declare(strict_types=1);

namespace App\Service\Presence;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Export Excel d'une période, mêmes feuilles que la maquette :
 * Bilan général, Pointage, Retenues, puis une feuille par agent.
 */
class ExportPresence
{
    private const MOIS = ['', 'Janvier', 'Février', 'Mars', 'Avril', 'Mai', 'Juin', 'Juillet', 'Août', 'Septembre', 'Octobre', 'Novembre', 'Décembre'];

    /**
     * @param array<string, mixed> $bilan résultat de BilanPresence::calculer()
     * @param bool $avecMontants false pour le coordonnateur : ni salaires, ni retenues, ni net
     */
    public function classeur(array $bilan, bool $avecMontants = true): Spreadsheet
    {
        $classeur = new Spreadsheet();
        $classeur->removeSheetByIndex(0);
        $periode = sprintf('Période du %s au %s · %d jours ouvrables', $bilan['debut']->format('d/m/Y'), $bilan['fin']->format('d/m/Y'), count($bilan['jours']));
        $usd = static fn (int $centimes): float => round($centimes / 100, 2);

        // ── Bilan général ──
        $g = [['Agent', 'Matricule', 'Fonction', 'Département', 'Présent', 'Retard', 'Absent', 'Excusé', 'Congé', 'Malade', 'Non pointé', 'Jours ouvrables', 'Présence %', 'Salaire USD', 'Retenue USD', 'Net USD']];
        foreach ($bilan['lignes'] as $l) {
            $a = $l['agent'];
            $t = $l['totaux'];
            $g[] = [$a->getNom(), $a->getMatricule(), $a->getFonction() ?? '', $a->getService()?->getNom() ?? '', $t['P'], $t['R'], $t['A'], $t['E'], $t['C'], $t['M'], $t['N'], $l['nbJours'], round($l['taux'], 1), $usd($l['salaireCentimes']), $usd($l['retenueCentimes']), $usd($l['netCentimes'])];
        }
        $T = $bilan['total'];
        $g[] = ['TOTAL (' . count($bilan['lignes']) . ')', '', '', '', $T['P'], $T['R'], $T['A'], $T['E'], $T['C'], $T['M'], $T['N'], '', '', $usd($T['salaireCentimes']), $usd($T['retenueCentimes']), $usd($T['netCentimes'])];
        if (!$avecMontants) {
            $g = array_map(static fn (array $ligne) => array_slice($ligne, 0, 13), $g);
        }
        $this->feuille($classeur, 'Bilan général', $periode, $g, $avecMontants ? ['N', 'O', 'P'] : []);

        // ── Pointage ──
        $q = [array_merge(['Agent'], array_map(static fn ($j) => $j->format('d/m'), $bilan['jours']), ['P', 'R', 'A', 'E', 'C', 'M'])];
        foreach ($bilan['lignes'] as $l) {
            $t = $l['totaux'];
            $q[] = array_merge([$l['agent']->getNom()], array_map(static fn ($c) => $c['statut'] ?? '', array_values($l['cases'])), [$t['P'], $t['R'], $t['A'], $t['E'], $t['C'], $t['M']]);
        }
        $this->feuille($classeur, 'Pointage', $periode, $q);

        // ── Retenues (comptable seulement) ──
        $r = $bilan['regles'];
        if ($avecMontants) {
            $rt = [['Agent', 'Département', 'Absences', 'Retenue absences USD', 'Retards', sprintf('Tranches de %d retards', $r['retardsParTranche']), 'Retenue retards USD', 'Total retenu USD']];
            foreach ($bilan['lignes'] as $l) {
                $rt[] = [$l['agent']->getNom(), $l['agent']->getService()?->getNom() ?? '', $l['totaux']['A'], $usd($l['retenueAbsencesCentimes']), $l['totaux']['R'], $l['tranchesRetard'], $usd($l['retenueRetardsCentimes']), $usd($l['retenueCentimes'])];
            }
            $rt[] = ['TOTAL', '', $T['A'], $usd($T['retenueAbsencesCentimes']), $T['R'], '', $usd($T['retenueRetardsCentimes']), $usd($T['retenueCentimes'])];
            $this->feuille($classeur, 'Retenues', sprintf('%s — %s USD par absence + %s USD par tranche de %d retards', $periode, number_format($r['absenceCentimes'] / 100, 2, ',', ' '), number_format($r['trancheCentimes'] / 100, 2, ',', ' '), $r['retardsParTranche']), $rt, ['D', 'G', 'H']);
        }

        // ── Une feuille par agent ──
        foreach ($bilan['lignes'] as $i => $l) {
            $a = $l['agent'];
            $t = $l['totaux'];
            $lignes = [
                ['Agent', $a->getNom()], ['Matricule', $a->getMatricule()], ['Fonction', $a->getFonction() ?? ''], ['Département', $a->getService()?->getNom() ?? ''],
                ['Présent', $t['P']], ['Retard', $t['R']], ['Absent', $t['A']], ['Excusé', $t['E']], ['Congé', $t['C']], ['Malade', $t['M']], ['Non pointé', $t['N']],
                ['Présence %', round($l['taux'], 1)],
            ];
            if ($avecMontants) {
                array_push($lignes, ['Salaire USD', $usd($l['salaireCentimes'])], ['Retenue USD', $usd($l['retenueCentimes'])], ['Net USD', $usd($l['netCentimes'])]);
            }
            array_push($lignes, [], ['Date', 'Statut', 'Heure d\'arrivée']);
            foreach ($l['cases'] as $cle => $c) {
                $heure = $c['pointage']?->getHeureArrivee()?->format('H:i') ?? '';
                $lignes[] = [(new \DateTimeImmutable($cle))->format('d/m/Y'), BilanPresence::libelle($c['statut']) . ($c['deduit'] ? ' (sans pointage)' : ''), $heure];
            }
            // Le numéro en tête rend chaque nom de feuille unique (31 caractères au plus).
            $titre = mb_substr((string) preg_replace('/[\\\\\/?*\[\]:]/', '', ($i + 1) . ' ' . $a->getNom()), 0, 31);
            $this->feuille($classeur, $titre, $periode, $lignes);
        }

        $classeur->setActiveSheetIndex(0);

        return $classeur;
    }

    public function nomFichier(int $mois, int $annee): string
    {
        return sprintf('DISPRO_Presences_%04d-%02d_%s.xlsx', $annee, $mois, strtr(self::MOIS[$mois], ['é' => 'e', 'û' => 'u']));
    }

    /**
     * @param list<list<mixed>> $donnees première ligne = en-têtes
     * @param list<string> $colonnesMontant colonnes au format monétaire
     */
    private function feuille(Spreadsheet $classeur, string $titre, string $sousTitre, array $donnees, array $colonnesMontant = []): Worksheet
    {
        $f = $classeur->createSheet();
        $f->setTitle($titre);
        $f->setCellValue('A1', $sousTitre);
        $f->getStyle('A1')->getFont()->setItalic(true);
        $f->fromArray($donnees, null, 'A3', true);

        $derniereColonne = $f->getHighestColumn();
        $derniereLigne = $f->getHighestRow();
        $f->getStyle("A3:{$derniereColonne}3")->getFont()->setBold(true);
        $f->freezePane('B4');
        foreach ($colonnesMontant as $col) {
            $f->getStyle("{$col}4:{$col}{$derniereLigne}")->getNumberFormat()->setFormatCode('#,##0.00 [$USD]');
        }
        foreach ($f->getColumnIterator() as $colonne) {
            $f->getColumnDimension($colonne->getColumnIndex())->setAutoSize(true);
        }

        return $f;
    }
}
