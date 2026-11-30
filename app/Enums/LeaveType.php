<?php

namespace App\Enums;

enum LeaveType: string
{
    case CUTI = 'CUTI';
    case SAKIT = 'SAKIT';
    case IZIN = 'IZIN';
    case DINAS_LUAR = 'DINAS_LUAR';

    /** Human label used by dashboards and exports. */
    public function label(): string
    {
        return match ($this) {
            self::CUTI => 'Cuti',
            self::SAKIT => 'Sakit',
            self::IZIN => 'Izin',
            self::DINAS_LUAR => 'Dinas Luar',
        };
    }
}
