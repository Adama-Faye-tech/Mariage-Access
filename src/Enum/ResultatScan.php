<?php

declare(strict_types=1);

namespace App\Enum;

enum ResultatScan: string
{
    case VALIDE = 'VALIDE';
    case DEJA_UTILISEE = 'DEJA_UTILISEE';
    case REVOQUEE = 'REVOQUEE';
    case INVALIDE = 'INVALIDE';

    public function getLabel(): string
    {
        return match ($this) {
            self::VALIDE => 'Invitation valide',
            self::DEJA_UTILISEE => 'Déjà utilisée',
            self::REVOQUEE => 'Invitation révoquée',
            self::INVALIDE => 'QR code invalide',
        };
    }

    public function getDecision(): string
    {
        return $this === self::VALIDE ? 'Entrée autorisée' : 'Entrée refusée';
    }

    public function getBadgeClass(): string
    {
        return match ($this) {
            self::VALIDE => 'badge-success',
            self::DEJA_UTILISEE => 'badge-warning',
            self::REVOQUEE, self::INVALIDE => 'badge-danger',
        };
    }

    public function isAllowed(): bool
    {
        return $this === self::VALIDE;
    }
}
