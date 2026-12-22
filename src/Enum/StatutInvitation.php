<?php

declare(strict_types=1);

namespace App\Enum;

enum StatutInvitation: string
{
    case NON_UTILISEE = 'NON_UTILISEE';
    case UTILISEE = 'UTILISEE';
    case REVOQUEE = 'REVOQUEE';

    public function getLabel(): string
    {
        return match ($this) {
            self::NON_UTILISEE => 'En attente',
            self::UTILISEE => 'Utilisée',
            self::REVOQUEE => 'Révoquée',
        };
    }

    public function getBadgeClass(): string
    {
        return match ($this) {
            self::NON_UTILISEE => 'badge-warning',
            self::UTILISEE => 'badge-success',
            self::REVOQUEE => 'badge-danger',
        };
    }
}
