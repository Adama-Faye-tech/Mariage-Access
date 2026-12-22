<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Invitation;
use App\Entity\Utilisateur;
use App\Repository\InvitationRepository;
use Doctrine\ORM\EntityManagerInterface;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

final readonly class InvitationImportService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private InvitationRepository $invitationRepository,
        private QrCodeService $qrCodeService,
    ) {
    }

    /**
     * Importe des invités depuis un classeur Excel (.xlsx/.xls) ou un fichier CSV.
     * Supporte directement la structure :
     *  - Feuille "Contacts A-Z" : N° alphabétique | Nom | Numéro de téléphone | Autres noms relevés
     *  - Feuille "Sans numéro" (optionnelle) : N° | Nom | Remarque
     *
     * @return array{
     *     imported: int,
     *     skipped: int,
     *     errors: list<string>,
     *     warnings: list<string>,
     *     total_rows: int
     * }
     */
    public function importFromFile(
        string $filePath,
        ?Utilisateur $createdBy = null,
        bool $includeSansNumero = true,
        bool $preferAlias = false,
        bool $dryRun = false,
    ): array {
        if (!is_file($filePath)) {
            throw new \InvalidArgumentException(sprintf('Le fichier "%s" est introuvable.', $filePath));
        }

        $spreadsheet = IOFactory::load($filePath);

        // Charge les invitations existantes pour éviter tout doublon (numéro normalisé ou nom).
        $existingPhones = [];
        $existingNamesWithoutPhone = [];
        foreach ($this->invitationRepository->findAll() as $existing) {
            $normalizedPhone = $this->normalizePhone($existing->getTelephone());
            if ($normalizedPhone !== null) {
                $existingPhones[$normalizedPhone] = $existing->getNomInvite();
            } else {
                $existingNamesWithoutPhone[mb_strtolower(trim($existing->getNomInvite()))] = true;
            }
        }

        $imported = 0;
        $skipped = 0;
        $totalRows = 0;
        $errors = [];
        $warnings = [];

        $mainSheet = $spreadsheet->getSheetByName('Contacts A-Z') ?? $spreadsheet->getActiveSheet();
        $rowsToImport = $this->extractMainSheetRows($mainSheet);

        if ($includeSansNumero) {
            $sansNumeroSheet = $spreadsheet->getSheetByName('Sans numéro');
            if ($sansNumeroSheet !== null) {
                $rowsToImport = array_merge($rowsToImport, $this->extractSansNumeroRows($sansNumeroSheet));
            }
        }

        $batchCount = 0;

        foreach ($rowsToImport as $row) {
            ++$totalRows;
            $rawName = trim($row['nom']);
            $rawPhone = $row['telephone'] !== null ? trim($row['telephone']) : null;
            $rawAlias = $row['alias'] !== null ? trim($row['alias']) : null;
            $rowNote = $row['note'] !== null ? trim($row['note']) : null;
            $lineRef = $row['source'];

            if ($rawName === '') {
                $errors[] = sprintf('%s : nom vide, ligne ignorée.', $lineRef);
                continue;
            }

            // Si l'utilisateur choisit de privilégier l'alias, on prend le premier nom de la colonne.
            $displayName = $rawName;
            $noteParts = [];

            if ($rawAlias !== null && $rawAlias !== '') {
                if ($preferAlias) {
                    $aliases = array_map('trim', explode(';', $rawAlias));
                    $displayName = $aliases[0] !== '' ? $aliases[0] : $rawName;
                    $noteParts[] = sprintf('Autre nom dans le fichier : %s', $rawName);
                    if (count($aliases) > 1) {
                        $noteParts[] = sprintf('Autres variantes : %s', implode(' ; ', array_slice($aliases, 1)));
                    }
                } else {
                    $noteParts[] = sprintf('Autres noms relevés : %s', $rawAlias);
                }
            }

            if ($rowNote !== null && $rowNote !== '') {
                $noteParts[] = $rowNote;
            }

            if (mb_strtolower($displayName) === 'contact sans nom') {
                $warnings[] = sprintf('%s : « %s » (%s) — pensez à renseigner le vrai nom de cet invité.', $lineRef, $displayName, $rawPhone ?? 'sans numéro');
            }

            $normalizedPhone = $this->normalizePhone($rawPhone);
            $normalizedName = mb_strtolower($displayName);

            if ($normalizedPhone !== null) {
                if (isset($existingPhones[$normalizedPhone])) {
                    ++$skipped;
                    $warnings[] = sprintf(
                        '%s : doublon ignoré pour %s (%s déjà associé à « %s »).',
                        $lineRef,
                        $displayName,
                        $rawPhone,
                        $existingPhones[$normalizedPhone],
                    );
                    continue;
                }
                $existingPhones[$normalizedPhone] = $displayName;
            } else {
                if (isset($existingNamesWithoutPhone[$normalizedName])) {
                    ++$skipped;
                    $warnings[] = sprintf('%s : invité sans numéro déjà présent (« %s »), ignoré.', $lineRef, $displayName);
                    continue;
                }
                $existingNamesWithoutPhone[$normalizedName] = true;
            }

            $formattedPhone = $this->formatDisplayPhone($rawPhone);
            if ($rawPhone !== null && $rawPhone !== '' && $formattedPhone !== null && mb_strlen($formattedPhone) > 30) {
                $errors[] = sprintf('%s : numéro trop long pour « %s ».', $lineRef, $displayName);
                continue;
            }

            if (!$dryRun) {
                $invitation = (new Invitation())
                    ->setNomInvite(mb_substr($displayName, 0, 150))
                    ->setTelephone($formattedPhone)
                    ->setNote($noteParts !== [] ? mb_substr(implode(' | ', $noteParts), 0, 500) : null)
                    ->setCreatedBy($createdBy);

                $this->qrCodeService->generateForInvitation($invitation);
                $this->entityManager->persist($invitation);

                ++$batchCount;
                if ($batchCount % 25 === 0) {
                    $this->entityManager->flush();
                }
            }

            ++$imported;
        }

        if (!$dryRun && $batchCount > 0) {
            $this->entityManager->flush();
        }

        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        return [
            'imported' => $imported,
            'skipped' => $skipped,
            'errors' => $errors,
            'warnings' => $warnings,
            'total_rows' => $totalRows,
        ];
    }

    /**
     * @return list<array{nom: string, telephone: string|null, alias: string|null, note: string|null, source: string}>
     */
    private function extractMainSheetRows(Worksheet $sheet): array
    {
        $rows = $sheet->toArray(null, true, false, false);
        if (count($rows) <= 1) {
            return [];
        }

        $header = array_map(static fn ($v): string => mb_strtolower(trim((string) $v)), $rows[0]);
        $colNom = $this->findColumnIndex($header, ['nom', 'nom complet', 'invité', 'invite', 'nom_invite'], 1);
        $colTel = $this->findColumnIndex($header, ['numéro de téléphone', 'numero de telephone', 'téléphone', 'telephone', 'tel', 'numéro', 'numero'], 2);
        $colAlias = $this->findColumnIndex($header, ['autres noms relevés', 'autres noms releves', 'alias', 'autre nom'], 3);

        // Si le fichier CSV/Excel n'a que 2 colonnes (Nom | Téléphone), ajuste automatiquement les index.
        if (count($header) <= 2) {
            $colNom = 0;
            $colTel = 1;
            $colAlias = -1;
        }

        $sheetTitle = $sheet->getTitle();
        $result = [];

        for ($i = 1, $len = count($rows); $i < $len; ++$i) {
            $line = $rows[$i];
            $nom = trim((string) ($line[$colNom] ?? ''));
            $tel = $colTel >= 0 ? trim((string) ($line[$colTel] ?? '')) : '';
            $alias = $colAlias >= 0 ? trim((string) ($line[$colAlias] ?? '')) : '';

            if ($nom === '' && $tel === '') {
                continue;
            }

            $result[] = [
                'nom' => $nom,
                'telephone' => $tel !== '' ? $tel : null,
                'alias' => $alias !== '' ? $alias : null,
                'note' => null,
                'source' => sprintf('%s L%d', $sheetTitle, $i + 1),
            ];
        }

        return $result;
    }

    /**
     * @return list<array{nom: string, telephone: string|null, alias: string|null, note: string|null, source: string}>
     */
    private function extractSansNumeroRows(Worksheet $sheet): array
    {
        $rows = $sheet->toArray(null, true, false, false);
        if (count($rows) <= 1) {
            return [];
        }

        $header = array_map(static fn ($v): string => mb_strtolower(trim((string) $v)), $rows[0]);
        $colNom = $this->findColumnIndex($header, ['nom', 'nom complet', 'invité', 'invite'], 1);
        $colRemarque = $this->findColumnIndex($header, ['remarque', 'note', 'commentaire'], 2);
        $sheetTitle = $sheet->getTitle();
        $result = [];

        for ($i = 1, $len = count($rows); $i < $len; ++$i) {
            $line = $rows[$i];
            $nom = trim((string) ($line[$colNom] ?? ''));
            $remarque = $colRemarque >= 0 ? trim((string) ($line[$colRemarque] ?? '')) : '';

            if ($nom === '') {
                continue;
            }

            $result[] = [
                'nom' => $nom,
                'telephone' => null,
                'alias' => null,
                'note' => $remarque !== '' ? $remarque : 'Invité importé sans numéro de téléphone.',
                'source' => sprintf('%s L%d', $sheetTitle, $i + 1),
            ];
        }

        return $result;
    }

    /**
     * @param list<string> $header
     * @param list<string> $candidates
     */
    private function findColumnIndex(array $header, array $candidates, int $fallback): int
    {
        foreach ($header as $index => $label) {
            foreach ($candidates as $candidate) {
                if ($label === $candidate || str_contains($label, $candidate)) {
                    return $index;
                }
            }
        }

        return $fallback;
    }

    private function normalizePhone(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if ($digits === '') {
            return null;
        }

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 9 && str_starts_with($digits, '7')) {
            $digits = '221' . $digits;
        }

        return $digits;
    }

    private function formatDisplayPhone(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }

        $clean = trim($phone);
        if (str_starts_with($clean, '+')) {
            $digits = preg_replace('/\D+/', '', $clean) ?? '';

            return $digits !== '' ? '+' . $digits : null;
        }

        $digits = $this->normalizePhone($clean);

        return $digits !== null ? '+' . $digits : null;
    }
}
