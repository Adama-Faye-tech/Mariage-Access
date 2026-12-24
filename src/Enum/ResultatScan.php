<?php

declare(strict_types=1);

namespace App\Enum;

enum ResultatScan: string
{
    case VALIDE = 'VALIDE';
    case REENTREE_VALIDEE = 'REENTREE_VALIDEE';
    case SORTIE_VALIDEE = 'SORTIE_VALIDEE';
    case DEJA_PRESENT = 'DEJA_PRESENT';
    case NON_PRESENT = 'NON_PRESENT';
    case DEJA_UTILISEE = 'DEJA_UTILISEE';
    case REVOQUEE = 'REVOQUEE';
    case INVALIDE = 'INVALIDE';

    public function getLabel(): string
    {
        return match ($this) {
            self::VALIDE => 'Invitation valide',
            self::REENTREE_VALIDEE => 'Réentrée autorisée',
            self::SORTIE_VALIDEE => 'Sortie enregistrée',
            self::DEJA_PRESENT => 'Déjà à l\'intérieur',
            self::NON_PRESENT => 'Non présent à l\'intérieur',
            self::DEJA_UTILISEE => 'Déjà utilisée',
            self::REVOQUEE => 'Invitation révoquée',
            self::INVALIDE => 'QR code invalide',
        };
    }

    public function getDecision(): string
    {
        return match ($this) {
            self::VALIDE => 'Entrée autorisée',
            self::REENTREE_VALIDEE => 'Réentrée autorisée',
            self::SORTIE_VALIDEE => 'Sortie validée',
            self::DEJA_PRESENT, self::DEJA_UTILISEE, self::REVOQUEE, self::INVALIDE => 'Entrée refusée',
            self::NON_PRESENT => 'Sortie refusée',
        };
    }

    public function getBadgeClass(): string
    {
        return match ($this) {
            self::VALIDE, self::REENTREE_VALIDEE => 'badge-success',
            self::SORTIE_VALIDEE => 'badge-neutral',
            self::DEJA_PRESENT, self::DEJA_UTILISEE, self::NON_PRESENT => 'badge-warning',
            self::REVOQUEE, self::INVALIDE => 'badge-danger',
        };
    }

    public function isAllowed(): bool
    {
        return match ($this) {
            self::VALIDE, self::REENTREE_VALIDEE, self::SORTIE_VALIDEE => true,
            default => false,
        };
    }

    public function isEntrySuccess(): bool
    {
        return $this === self::VALIDE || $this === self::REENTREE_VALIDEE;
    }

    public function isExitSuccess(): bool
    {
        return $this === self::SORTIE_VALIDEE;
    }
}
