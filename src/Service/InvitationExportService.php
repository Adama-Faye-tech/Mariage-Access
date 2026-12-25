<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Invitation;
use App\Repository\InvitationRepository;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class InvitationExportService
{
    public function __construct(
        private InvitationRepository $invitationRepository,
        private InvitationCardRendererService $cardRenderer,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * Génère un fichier Excel (.xlsx) temporaire contenant toutes les invitations (ou celles d'un dossier)
     * (sheet 1 : Invitations A-Z, sheet 2 : Statistiques réelles).
     *
     * @return string Chemin absolu du fichier temporaire créé (à supprimer après envoi)
     */
    public function exportAllToExcel(?string $dossier = null): string
    {
        $cleanDossier = ($dossier !== null && trim($dossier) !== '') ? trim($dossier) : null;
        $invitations = $this->invitationRepository->findForExport($cleanDossier);
        $stats = $this->invitationRepository->getStatistiques();

        $spreadsheet = new Spreadsheet();
        $titleSuffix = $cleanDossier !== null ? ' — Dossier ' . $cleanDossier : '';
        $spreadsheet->getProperties()
            ->setCreator('Mariage Access — Mr & Mrs Fall')
            ->setTitle('Liste officielle des invitations — Mr & Mrs Fall' . $titleSuffix)
            ->setSubject('Export complet des invitations et références QR' . $titleSuffix);

        // --- Feuille 1 : Toutes les invitations ---
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Invitations');

        $headers = [
            'N°',
            'ID',
            'Référence',
            'Nom complet',
            'Téléphone',
            'Dossier',
            'Table / Zone',
            'Statut',
            'Présence actuelle',
            'Première entrée',
            'Dernière entrée',
            'Dernière sortie',
            'Note',
            'Date de création',
            'Lien Carte (Admin)',
            'Fichier QR',
        ];

        $sheet->fromArray($headers, null, 'A1');

        $lastCol = 'P';
        $sheet->getStyle("A1:{$lastCol}1")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 11],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '7A131B']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(26);
        $sheet->freezePane('A2');

        $rowNum = 2;
        $seq = 1;
        foreach ($invitations as $invitation) {
            $cardUrl = $this->urlGenerator->generate(
                'app_invitation_carte',
                ['id' => $invitation->getId()],
                UrlGeneratorInterface::ABSOLUTE_URL,
            );

            $sheet->setCellValue("A{$rowNum}", $seq++);
            $sheet->setCellValue("B{$rowNum}", $invitation->getId());
            $sheet->setCellValueExplicit("C{$rowNum}", $invitation->getCodePublic(), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("D{$rowNum}", $invitation->getNomInvite(), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("E{$rowNum}", $invitation->getTelephone() ?? '', DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("F{$rowNum}", $invitation->getDossier() ?? '', DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("G{$rowNum}", $invitation->getTableLabel() ?? '', DataType::TYPE_STRING);
            $sheet->setCellValue("H{$rowNum}", $invitation->getStatut()->getLabel());
            $sheet->setCellValue("I{$rowNum}", $invitation->getEtatPresence()->getLabel());
            $sheet->setCellValue("J{$rowNum}", $invitation->getUsedAt()?->format('d/m/Y H:i:s') ?? '');
            $sheet->setCellValue("K{$rowNum}", $invitation->getLastEntryAt()?->format('d/m/Y H:i:s') ?? '');
            $sheet->setCellValue("L{$rowNum}", $invitation->getLastExitAt()?->format('d/m/Y H:i:s') ?? '');
            $sheet->setCellValueExplicit("M{$rowNum}", $invitation->getNote() ?? '', DataType::TYPE_STRING);
            $sheet->setCellValue("N{$rowNum}", $invitation->getCreatedAt()->format('d/m/Y H:i'));
            $sheet->setCellValue("O{$rowNum}", $cardUrl);
            $sheet->getCell("O{$rowNum}")->getHyperlink()->setUrl($cardUrl);
            $sheet->setCellValueExplicit("P{$rowNum}", $invitation->getQrFilename() ?? '', DataType::TYPE_STRING);

            if ($rowNum % 2 === 0) {
                $sheet->getStyle("A{$rowNum}:{$lastCol}{$rowNum}")
                    ->getFill()
                    ->setFillType(Fill::FILL_SOLID)
                    ->getStartColor()
                    ->setRGB('FBF3E8');
            }

            ++$rowNum;
        }

        $lastDataRow = max(1, $rowNum - 1);
        $sheet->setAutoFilter("A1:{$lastCol}{$lastDataRow}");

        foreach (range('A', $lastCol) as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        // --- Feuille 2 : Statistiques ---
        $summary = $spreadsheet->createSheet();
        $summary->setTitle('Statistiques');
        $summary->fromArray([
            ['Indicateur', 'Valeur'],
            ['Événement', 'Mariage de Mr & Mrs Fall — 25 décembre 2026 (Salle ERNAM, Yoff)'],
            ['Dossier exporté', $cleanDossier ?? 'Tous les dossiers'],
            ['Lignes dans cet export', count($invitations)],
            ['Export généré le', (new \DateTimeImmutable())->format('d/m/Y à H:i:s')],
            ['Total invitations (global)', $stats['total']],
            ['En attente (global)', $stats['attente']],
            ['Utilisées (global)', $stats['utilisees']],
            ['À l\'intérieur actuellement', $stats['presents']],
            ['Sortis actuellement', $stats['sortis']],
            ['Révoquées (global)', $stats['revoquees']],
            ['Taux de présence (%)', $stats['taux_presence']],
        ], null, 'A1');

        $summary->getStyle('A1:B1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'A97C2F']],
        ]);
        $summary->getColumnDimension('A')->setAutoSize(true);
        $summary->getColumnDimension('B')->setAutoSize(true);

        $spreadsheet->setActiveSheetIndex(0);

        $tmpFile = tempnam(sys_get_temp_dir(), 'ma_export_xlsx_');
        if ($tmpFile === false) {
            throw new \RuntimeException('Impossible de créer le fichier temporaire Excel.');
        }

        $writer = new Xlsx($spreadsheet);
        $writer->save($tmpFile);

        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        return $tmpFile;
    }

    /**
     * Crée une archive ZIP temporaire contenant toutes les cartes d'invitation complètes
     * (ou uniquement celles d'un dossier donné) : MA-XXXX-XXXX_Nom_Invite.jpg.
     *
     * @return array{path: string, count: int, missing: int}
     */
    public function exportAllCardsToZip(?string $dossier = null): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('L\'extension PHP zip est requise pour générer l\'archive.');
        }

        $cleanDossier = ($dossier !== null && trim($dossier) !== '') ? trim($dossier) : null;
        $invitations = $this->invitationRepository->findForExport($cleanDossier);

        $tmpFile = tempnam(sys_get_temp_dir(), 'ma_cards_zip_');
        if ($tmpFile === false) {
            throw new \RuntimeException('Impossible de créer l\'archive temporaire ZIP.');
        }

        $workDir = sys_get_temp_dir() . '/ma_cards_' . bin2hex(random_bytes(8));
        if (!mkdir($workDir, 0700, true) && !is_dir($workDir)) {
            @unlink($tmpFile);
            throw new \RuntimeException('Impossible de créer le dossier temporaire des cartes.');
        }

        $zip = new \ZipArchive();
        if ($zip->open($tmpFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            @rmdir($workDir);
            @unlink($tmpFile);
            throw new \RuntimeException('Impossible d\'ouvrir l\'archive ZIP en écriture.');
        }

        $added = 0;
        $missing = 0;
        $tempFiles = [];

        try {
            foreach ($invitations as $invitation) {
                $rendered = $this->cardRenderer->renderCardForInvitation($invitation, 'jpg');
                if ($rendered === null) {
                    ++$missing;
                    continue;
                }

                $slug = (string) preg_replace('/[^a-zA-Z0-9]+/', '_', $invitation->getNomInvite());
                $slug = trim($slug, '_') ?: 'invite';
                $slug = substr($slug, 0, 60);
                $entryName = sprintf('%s_%s.%s', $invitation->getCodePublic(), $slug, $rendered['extension']);
                $cardPath = $workDir . '/' . $entryName;

                if (file_put_contents($cardPath, $rendered['data']) === false) {
                    ++$missing;
                    continue;
                }
                $tempFiles[] = $cardPath;

                // Stocke les JPEG déjà compressés sans recompression CPU inutile
                if ($zip->addFile($cardPath, $entryName)) {
                    $zip->setCompressionName($entryName, \ZipArchive::CM_STORE);
                    ++$added;
                }
            }

            $zip->close();
        } finally {
            foreach ($tempFiles as $f) {
                @unlink($f);
            }
            @rmdir($workDir);
        }

        return [
            'path' => $tmpFile,
            'count' => $added,
            'missing' => $missing,
        ];
    }

    /**
     * Alias conservé pour compatibilité : exporte les cartes complètes.
     *
     * @return array{path: string, count: int, missing: int}
     */
    public function exportAllQrToZip(): array
    {
        return $this->exportAllCardsToZip();
    }
}
