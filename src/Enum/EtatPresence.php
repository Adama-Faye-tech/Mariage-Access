<?php

declare(strict_types=1);

namespace App\Enum;

enum EtatPresence: string
{
    case ABSENT = 'ABSENT';
    case PRESENT = 'PRESENT';
    case SORTI = 'SORTI';

    public function getLabel(): string
    {
        return match ($this) {
            self::ABSENT => 'Pas encore entré',
            self::PRESENT => 'À l\'intérieur',
            self::SORTI => 'Sorti',
        };
    }

    public function getBadgeClass(): string
    {
        return match ($this) {
            self::ABSENT => 'badge-neutral',
            self::PRESENT => 'badge-success',
            self::SORTI => 'badge-warning',
        };
    }
}
