<?php

namespace App\Service\Export;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Classeur Excel (.xlsx) prêt à être retravaillé ou annexé :
 * bloc d'identification en tête de chaque feuille, en-têtes figés et filtrables,
 * totaux en formules (=SOMME), formats numériques et dates natifs, mise en page d'impression.
 *
 * Feuille = [
 *   'nom'      => 'Journal',                      // onglet (31 car. max)
 *   'titre'    => 'Journal des mouvements',
 *   'colonnes' => [['libelle' => 'Date', 'format' => 'datetime|date|int|montant|text', 'largeur' => 18, 'total' => false], …],
 *   'lignes'   => [[valeur, valeur, …], …],
 *   'note'     => 'texte facultatif sous le tableau',
 * ]
 */
class ExcelExporter
{
    private const ENTETE_FOND  = '1E293B';
    private const TOTAL_FOND   = 'E2E8F0';

    /**
     * @param array<string, string> $meta     lignes d'identification (Période, Filtres, Édité par…)
     * @param array<int, array>     $feuilles
     */
    public function reponse(string $titreDocument, array $meta, array $feuilles, string $nomFichier, ?string $auteur = null): StreamedResponse
    {
        $classeur = new Spreadsheet();
        $classeur->getProperties()
            ->setCreator($auteur ?? 'Dispromalt')
            ->setCompany('Dispromalt')
            ->setTitle($titreDocument)
            ->setSubject($titreDocument);
        $classeur->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);
        $classeur->removeSheetByIndex(0);

        foreach ($feuilles as $f) {
            $this->ajouterFeuille($classeur, $f, $titreDocument, $meta);
        }
        $classeur->setActiveSheetIndex(0);

        $response = new StreamedResponse(function () use ($classeur) {
            (new Xlsx($classeur))->save('php://output');
            $classeur->disconnectWorksheets();
        });
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $nomFichier,
            preg_replace('/[^A-Za-z0-9._-]/', '_', (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $nomFichier))
        ));
        $response->headers->set('Cache-Control', 'max-age=0, private');
        return $response;
    }

    private function ajouterFeuille(Spreadsheet $classeur, array $f, string $titreDocument, array $meta): void
    {
        $ws = $classeur->createSheet();
        $ws->setTitle(mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', $f['nom']), 0, 31));

        $colonnes = $f['colonnes'];
        $nbCol    = count($colonnes);
        $derniere = Coordinate::stringFromColumnIndex($nbCol);

        // ── Bloc d'identification ─────────────────────────────
        $ws->setCellValue('A1', 'DISPROMALT');
        $ws->getStyle('A1')->getFont()->setBold(true)->setSize(14)->getColor()->setRGB('4F46E5');
        $ws->setCellValue('A2', $titreDocument . ($f['titre'] !== $titreDocument ? ' — ' . $f['titre'] : ''));
        $ws->getStyle('A2')->getFont()->setBold(true)->setSize(12);

        $ligne = 3;
        foreach ($meta as $libelle => $valeur) {
            $ws->setCellValue('A' . $ligne, $libelle);
            $ws->setCellValue('B' . $ligne, $valeur);
            $ws->getStyle('A' . $ligne)->getFont()->setBold(true)->getColor()->setRGB('475569');
            $ws->mergeCells('B' . $ligne . ':' . ($nbCol >= 2 ? $derniere : 'B') . $ligne);
            $ligne++;
        }
        $ligne++;

        // ── En-têtes ──────────────────────────────────────────
        $ligneEntete = $ligne;
        foreach ($colonnes as $i => $col) {
            $lettre = Coordinate::stringFromColumnIndex($i + 1);
            $ws->setCellValue($lettre . $ligneEntete, $col['libelle']);
            $ws->getColumnDimension($lettre)->setWidth($col['largeur'] ?? 14);
        }
        $plageEntete = 'A' . $ligneEntete . ':' . $derniere . $ligneEntete;
        $ws->getStyle($plageEntete)->applyFromArray([
            'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::ENTETE_FOND]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
        $ws->getRowDimension($ligneEntete)->setRowHeight(28);

        // ── Données ───────────────────────────────────────────
        $ligne = $ligneEntete + 1;
        $premiereDonnee = $ligne;
        foreach ($f['lignes'] as $valeurs) {
            foreach ($colonnes as $i => $col) {
                $lettre = Coordinate::stringFromColumnIndex($i + 1);
                $v = $valeurs[$i] ?? null;
                $cellule = $lettre . $ligne;
                $format = $col['format'] ?? 'text';
                if ($v instanceof \DateTimeInterface) {
                    $ws->setCellValue($cellule, ExcelDate::PHPToExcel($v));
                    $ws->getStyle($cellule)->getNumberFormat()->setFormatCode($format === 'date' ? 'dd/mm/yyyy' : 'dd/mm/yyyy hh:mm');
                } elseif ($format === 'int' && $v !== null && $v !== '') {
                    $ws->setCellValue($cellule, (int) $v);
                    $ws->getStyle($cellule)->getNumberFormat()->setFormatCode('#,##0;[Red]-#,##0');
                } elseif ($format === 'montant' && $v !== null && $v !== '') {
                    $ws->setCellValue($cellule, (float) $v);
                    $ws->getStyle($cellule)->getNumberFormat()->setFormatCode('#,##0.00;[Red]-#,##0.00');
                } else {
                    $ws->setCellValueExplicit($cellule, (string) ($v ?? ''), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                }
            }
            $ligne++;
        }
        $derniereDonnee = $ligne - 1;

        if ($derniereDonnee >= $premiereDonnee) {
            $ws->getStyle('A' . $premiereDonnee . ':' . $derniere . $derniereDonnee)->getBorders()->getAllBorders()
                ->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('CBD5E1');
            $ws->setAutoFilter('A' . $ligneEntete . ':' . $derniere . $derniereDonnee);
        } else {
            $ws->setCellValue('A' . $ligne, 'Aucune donnée sur la période et les filtres choisis.');
            $ws->getStyle('A' . $ligne)->getFont()->setItalic(true)->getColor()->setRGB('64748B');
            $ligne++;
        }

        // ── Totaux (formules) ─────────────────────────────────
        $aDesTotaux = array_filter($colonnes, fn ($c) => !empty($c['total']));
        if ($aDesTotaux && $derniereDonnee >= $premiereDonnee) {
            $ws->setCellValue('A' . $ligne, 'TOTAL');
            foreach ($colonnes as $i => $col) {
                if (empty($col['total'])) {
                    continue;
                }
                $lettre = Coordinate::stringFromColumnIndex($i + 1);
                $ws->setCellValue($lettre . $ligne, sprintf('=SUM(%1$s%2$d:%1$s%3$d)', $lettre, $premiereDonnee, $derniereDonnee));
                $ws->getStyle($lettre . $ligne)->getNumberFormat()->setFormatCode('#,##0;[Red]-#,##0');
            }
            $ws->getStyle('A' . $ligne . ':' . $derniere . $ligne)->applyFromArray([
                'font'    => ['bold' => true],
                'fill'    => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::TOTAL_FOND]],
                'borders' => ['top' => ['borderStyle' => Border::BORDER_MEDIUM]],
            ]);
            $ligne++;
        }

        if (!empty($f['note'])) {
            $ligne++;
            $ws->setCellValue('A' . $ligne, $f['note']);
            $ws->getStyle('A' . $ligne)->getFont()->setItalic(true)->getColor()->setRGB('64748B');
        }

        // ── Confort & impression ──────────────────────────────
        $ws->freezePane('A' . ($ligneEntete + 1));
        $ws->getPageSetup()
            ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
            ->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setFitToWidth(1)
            ->setFitToHeight(0)
            ->setRowsToRepeatAtTopByStartAndEnd($ligneEntete, $ligneEntete);
        $ws->getHeaderFooter()->setOddFooter('&L&8Dispromalt — ' . $titreDocument . '&R&8Page &P / &N');
        $ws->setSelectedCell('A' . ($ligneEntete + 1));
    }
}
