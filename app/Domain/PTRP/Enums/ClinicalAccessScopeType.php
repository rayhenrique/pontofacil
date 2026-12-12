<?php

namespace App\Domain\PTRP\Enums;

enum ClinicalAccessScopeType: string
{
    case Global = 'global';
    case Establishment = 'establishment';
    case Sector = 'sector';

    public function label(): string
    {
        return match ($this) {
            self::Global => 'Global (todos os estabelecimentos e setores)',
            self::Establishment => 'Estabelecimento específico',
            self::Sector => 'Setor específico',
        };
    }
}
