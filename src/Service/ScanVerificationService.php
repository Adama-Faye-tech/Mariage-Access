<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\HistoriqueScan;
use App\Entity\Invitation;
use App\Entity\Utilisateur;
use App\Enum\EtatPresence;
use App\Enum\ResultatScan;
use App\Enum\StatutInvitation;
use App\Enum\TypeScan;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ScanVerificationService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private QrCodeService $qrCodeService,
    ) {
    }

    /**
     * Vérifie et applique de manière ATOMIQUE un contrôle d'entrée, sortie ou réentrée
     * via une transaction SQL avec verrou exclusif (SELECT ... FOR UPDATE) et UPDATE conditionnel.
     *
     * @return array{
     *     historique_id: int|null,
     *     type_scan: TypeScan,
     *     resultat: ResultatScan,
     *     allowed: bool,
     *     decision: string,
     *     label: string,
     *     message: string,
     *     invite: string|null,
     *     table: string|null,
     *     code_public: string|null,
     *     etat_presence: EtatPresence|null,
     *     last_entry_at: string|null,
     *     last_exit_at: string|null,
     *     used_at: string|null,
     *     scanned_at: string,
     *     visual_check_required: bool
     * }
     */
    public function verifyAndProcess(
        string $rawToken,
        Utilisateur $agent,
        TypeScan $typeScan = TypeScan::ENTREE,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        $cleanToken = trim($rawToken);
        $now = new \DateTimeImmutable();

        if ($cleanToken === '' || strlen($cleanToken) < 16 || strlen($cleanToken) > 256) {
            $hash = $cleanToken !== '' ? $this->qrCodeService->hashToken($cleanToken) : null;
            $historique = $this->createHistorique(
                invitation: null,
                agent: $agent,
                tokenHash: $hash,
                typeScan: $typeScan,
                resultat: ResultatScan::INVALIDE,
                message: 'QR code invalide ou format non reconnu.',
                ipAddress: $ipAddress,
                userAgent: $userAgent,
                scannedAt: $now,
            );
            $this->entityManager->persist($historique);
            $this->entityManager->flush();

            return $this->formatResponse($historique, null, null, null, null, null, null, null);
        }

        $tokenHash = $this->qrCodeService->hashToken($cleanToken);
        $connection = $this->entityManager->getConnection();
        $nowSql = $now->format('Y-m-d H:i:s');

        $platformClass = $connection->getDatabasePlatform()::class;
        $lockClause = (
            stripos($platformClass, 'MySQL') !== false
            || stripos($platformClass, 'MariaDB') !== false
            || stripos($platformClass, 'PostgreSQL') !== false
        ) ? ' FOR UPDATE' : '';

        $connection->beginTransaction();

        try {
            // Verrouillage exclusif de la ligne invitation avant toute décision :
            // plusieurs scans simultanés sur le même QR code sont sérialisés strictement.
            /** @var array<string, mixed>|false $row */
            $row = $connection->fetchAssociative(
                'SELECT id, code_public, nom_invite, table_label, statut, etat_presence, used_at, last_entry_at, last_exit_at '
                . 'FROM invitation WHERE token_hash = :hash LIMIT 1' . $lockClause,
                ['hash' => $tokenHash],
            );

            if ($row === false) {
                $historique = $this->createHistorique(
                    invitation: null,
                    agent: $agent,
                    tokenHash: $tokenHash,
                    typeScan: $typeScan,
                    resultat: ResultatScan::INVALIDE,
                    message: 'QR code inconnu — aucune invitation correspondante.',
                    ipAddress: $ipAddress,
                    userAgent: $userAgent,
                    scannedAt: $now,
                );
                $this->entityManager->persist($historique);
                $this->entityManager->flush();
                $connection->commit();

                return $this->formatResponse($historique, null, null, null, null, null, null, null);
            }

            $invitationId = (int) $row['id'];
            $invitationRef = $this->entityManager->getReference(Invitation::class, $invitationId);
            $guestName = (string) $row['nom_invite'];
            $tableLabel = isset($row['table_label']) && $row['table_label'] !== '' ? (string) $row['table_label'] : null;
            $codePublic = (string) $row['code_public'];
            $usedAt = isset($row['used_at']) && $row['used_at'] !== null ? (string) $row['used_at'] : null;
            $lastEntryAt = isset($row['last_entry_at']) && $row['last_entry_at'] !== null ? (string) $row['last_entry_at'] : $usedAt;
            $lastExitAt = isset($row['last_exit_at']) && $row['last_exit_at'] !== null ? (string) $row['last_exit_at'] : null;

            $currentStatus = StatutInvitation::tryFrom((string) $row['statut']) ?? StatutInvitation::NON_UTILISEE;
            $currentPresence = EtatPresence::tryFrom((string) ($row['etat_presence'] ?? 'ABSENT')) ?? EtatPresence::ABSENT;

            // Compatibilité sécurité : une invitation déjà marquée UTILISEE sans état de sortie
            // est traitée comme PRESENT afin d'empêcher tout contournement anti-passback.
            if ($currentStatus === StatutInvitation::UTILISEE && $currentPresence === EtatPresence::ABSENT) {
                $currentPresence = EtatPresence::PRESENT;
            }

            if ($currentStatus === StatutInvitation::REVOQUEE) {
                $resultat = ResultatScan::REVOQUEE;
                $message = 'Invitation révoquée par l\'administrateur — accès refusé.';
                $newPresence = $currentPresence;
            } elseif ($typeScan === TypeScan::ENTREE) {
                [$resultat, $message, $newPresence, $usedAt, $lastEntryAt] = $this->handleEntry(
                    connection: $connection,
                    invitationId: $invitationId,
                    currentStatus: $currentStatus,
                    currentPresence: $currentPresence,
                    usedAt: $usedAt,
                    lastEntryAt: $lastEntryAt,
                    lastExitAt: $lastExitAt,
                    nowSql: $nowSql,
                );
            } else {
                [$resultat, $message, $newPresence, $lastExitAt] = $this->handleExit(
                    connection: $connection,
                    invitationId: $invitationId,
                    currentPresence: $currentPresence,
                    lastExitAt: $lastExitAt,
                    nowSql: $nowSql,
                );
            }

            $historique = $this->createHistorique(
                invitation: $invitationRef,
                agent: $agent,
                tokenHash: $tokenHash,
                typeScan: $typeScan,
                resultat: $resultat,
                message: $message,
                ipAddress: $ipAddress,
                userAgent: $userAgent,
                scannedAt: $now,
            );

            $this->entityManager->persist($historique);
            $this->entityManager->flush();
            $connection->commit();

            return $this->formatResponse(
                $historique,
                $guestName,
                $tableLabel,
                $codePublic,
                $newPresence,
                $lastEntryAt,
                $lastExitAt,
                $usedAt,
            );
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $e;
        }
    }

    /**
     * Conservé pour compatibilité rétroactive (équivaut à verifyAndProcess(..., TypeScan::ENTREE)).
     *
     * @return array<string, mixed>
     */
    public function verifyAndConsume(
        string $rawToken,
        Utilisateur $agent,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        return $this->verifyAndProcess($rawToken, $agent, TypeScan::ENTREE, $ipAddress, $userAgent);
    }

    /**
     * @return array{0: ResultatScan, 1: string, 2: EtatPresence, 3: string|null, 4: string|null}
     */
    private function handleEntry(
        \Doctrine\DBAL\Connection $connection,
        int $invitationId,
        StatutInvitation $currentStatus,
        EtatPresence $currentPresence,
        ?string $usedAt,
        ?string $lastEntryAt,
        ?string $lastExitAt,
        string $nowSql,
    ): array {
        // 1er scan : NON_UTILISEE & ABSENT -> UTILISEE & PRESENT
        if ($currentStatus === StatutInvitation::NON_UTILISEE && $currentPresence === EtatPresence::ABSENT) {
            $affected = $connection->executeStatement(
                'UPDATE invitation '
                . 'SET statut = :used, etat_presence = :present, used_at = :now, last_entry_at = :now, updated_at = :now '
                . 'WHERE id = :id AND statut = :pending AND etat_presence = :absent',
                [
                    'used' => StatutInvitation::UTILISEE->value,
                    'present' => EtatPresence::PRESENT->value,
                    'now' => $nowSql,
                    'id' => $invitationId,
                    'pending' => StatutInvitation::NON_UTILISEE->value,
                    'absent' => EtatPresence::ABSENT->value,
                ],
            );

            if ($affected === 1) {
                return [
                    ResultatScan::VALIDE,
                    'Première entrée autorisée. Vérifiez visuellement le nom de l\'invité.',
                    EtatPresence::PRESENT,
                    $nowSql,
                    $nowSql,
                ];
            }

            return [
                ResultatScan::DEJA_PRESENT,
                'Validation concurrente détectée — cet invité est déjà à l\'intérieur.',
                EtatPresence::PRESENT,
                $usedAt,
                $lastEntryAt,
            ];
        }

        // Réentrée après une sortie enregistrée : SORTI -> PRESENT
        if ($currentPresence === EtatPresence::SORTI) {
            $affected = $connection->executeStatement(
                'UPDATE invitation '
                . 'SET statut = :used, etat_presence = :present, last_entry_at = :now, updated_at = :now '
                . 'WHERE id = :id AND statut != :revoked AND etat_presence = :exited',
                [
                    'used' => StatutInvitation::UTILISEE->value,
                    'present' => EtatPresence::PRESENT->value,
                    'now' => $nowSql,
                    'id' => $invitationId,
                    'revoked' => StatutInvitation::REVOQUEE->value,
                    'exited' => EtatPresence::SORTI->value,
                ],
            );

            if ($affected === 1) {
                $exitInfo = $lastExitAt !== null ? sprintf(' (sortie précédente le %s)', $this->formatDateFr($lastExitAt)) : '';

                return [
                    ResultatScan::REENTREE_VALIDEE,
                    'Réentrée autorisée' . $exitInfo . '. Vérifiez visuellement le nom de l\'invité.',
                    EtatPresence::PRESENT,
                    $usedAt,
                    $nowSql,
                ];
            }

            return [
                ResultatScan::DEJA_PRESENT,
                'Validation concurrente détectée — réentrée déjà enregistrée.',
                EtatPresence::PRESENT,
                $usedAt,
                $lastEntryAt,
            ];
        }

        // Déjà à l'intérieur -> REFUS anti-fraude / anti-passback !
        $entryInfo = $lastEntryAt !== null
            ? sprintf('Invité déjà à l\'intérieur depuis le %s — entrée refusée (possible partage du QR code).', $this->formatDateFr($lastEntryAt))
            : 'Invité déjà à l\'intérieur — entrée refusée.';

        return [
            ResultatScan::DEJA_PRESENT,
            $entryInfo,
            EtatPresence::PRESENT,
            $usedAt,
            $lastEntryAt,
        ];
    }

    /**
     * @return array{0: ResultatScan, 1: string, 2: EtatPresence, 3: string|null}
     */
    private function handleExit(
        \Doctrine\DBAL\Connection $connection,
        int $invitationId,
        EtatPresence $currentPresence,
        ?string $lastExitAt,
        string $nowSql,
    ): array {
        if ($currentPresence === EtatPresence::PRESENT) {
            $affected = $connection->executeStatement(
                'UPDATE invitation '
                . 'SET etat_presence = :exited, last_exit_at = :now, updated_at = :now '
                . 'WHERE id = :id AND statut != :revoked AND etat_presence = :present',
                [
                    'exited' => EtatPresence::SORTI->value,
                    'now' => $nowSql,
                    'id' => $invitationId,
                    'revoked' => StatutInvitation::REVOQUEE->value,
                    'present' => EtatPresence::PRESENT->value,
                ],
            );

            if ($affected === 1) {
                return [
                    ResultatScan::SORTIE_VALIDEE,
                    'Sortie enregistrée. Une réentrée est désormais possible au poste d\'entrée.',
                    EtatPresence::SORTI,
                    $nowSql,
                ];
            }

            return [
                ResultatScan::NON_PRESENT,
                'Sortie concurrente détectée — aucune présence active.',
                EtatPresence::SORTI,
                $lastExitAt,
            ];
        }

        $message = $currentPresence === EtatPresence::SORTI
            ? ($lastExitAt !== null
                ? sprintf('Sortie déjà enregistrée le %s — l\'invité n\'est pas à l\'intérieur.', $this->formatDateFr($lastExitAt))
                : 'Sortie déjà enregistrée — l\'invité n\'est pas à l\'intérieur.')
            : 'Cet invité n\'a pas encore été scanné à l\'entrée — sortie refusée.';

        return [
            ResultatScan::NON_PRESENT,
            $message,
            $currentPresence,
            $lastExitAt,
        ];
    }

    private function createHistorique(
        ?Invitation $invitation,
        Utilisateur $agent,
        ?string $tokenHash,
        TypeScan $typeScan,
        ResultatScan $resultat,
        string $message,
        ?string $ipAddress,
        ?string $userAgent,
        \DateTimeImmutable $scannedAt,
    ): HistoriqueScan {
        return (new HistoriqueScan())
            ->setInvitation($invitation)
            ->setAgent($agent)
            ->setTokenHashTente($tokenHash)
            ->setTypeScan($typeScan)
            ->setResultat($resultat)
            ->setMessage($message)
            ->setIpAddress($ipAddress)
            ->setUserAgent($userAgent)
            ->setScannedAt($scannedAt);
    }

    /**
     * @return array{
     *     historique_id: int|null,
     *     type_scan: TypeScan,
     *     resultat: ResultatScan,
     *     allowed: bool,
     *     decision: string,
     *     label: string,
     *     message: string,
     *     invite: string|null,
     *     table: string|null,
     *     code_public: string|null,
     *     etat_presence: EtatPresence|null,
     *     last_entry_at: string|null,
     *     last_exit_at: string|null,
     *     used_at: string|null,
     *     scanned_at: string,
     *     visual_check_required: bool
     * }
     */
    private function formatResponse(
        HistoriqueScan $historique,
        ?string $guestName,
        ?string $tableLabel,
        ?string $codePublic,
        ?EtatPresence $etatPresence,
        ?string $lastEntryAt,
        ?string $lastExitAt,
        ?string $usedAt,
    ): array {
        $resultat = $historique->getResultat();

        return [
            'historique_id' => $historique->getId(),
            'type_scan' => $historique->getTypeScan(),
            'resultat' => $resultat,
            'allowed' => $resultat->isAllowed(),
            'decision' => $resultat->getDecision(),
            'label' => $resultat->getLabel(),
            'message' => $historique->getMessage(),
            'invite' => $guestName,
            'table' => $tableLabel,
            'code_public' => $codePublic,
            'etat_presence' => $etatPresence,
            'last_entry_at' => $lastEntryAt !== null ? $this->formatDateFr($lastEntryAt) : null,
            'last_exit_at' => $lastExitAt !== null ? $this->formatDateFr($lastExitAt) : null,
            'used_at' => $usedAt !== null ? $this->formatDateFr($usedAt) : null,
            'scanned_at' => $historique->getScannedAt()->format('d/m/Y H:i:s'),
            'visual_check_required' => $guestName !== null && $resultat->isAllowed(),
        ];
    }

    private function formatDateFr(string $sqlDate): string
    {
        try {
            return (new \DateTimeImmutable($sqlDate))->format('d/m/Y à H:i:s');
        } catch (\Throwable) {
            return $sqlDate;
        }
    }
}
