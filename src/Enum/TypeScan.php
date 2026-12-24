<?php

declare(strict_types=1);

namespace App\Enum;

enum TypeScan: string
{
    case ENTREE = 'ENTREE';
    case SORTIE = 'SORTIE';

    public function getLabel(): string
    {
        return match ($this) {
            self::ENTREE => 'Entrée',
            self::SORTIE => 'Sortie',
        };
    }

    public function getPosteLabel(): string
    {
        return match ($this) {
            self::ENTREE => 'Poste d\'entrée',
            self::SORTIE => 'Poste de sortie',
        };
    }

    public function getBadgeClass(): string
    {
        return match ($this) {
            self::ENTREE => 'badge-success',
            self::SORTIE => 'badge-warning',
        };
    }
}
