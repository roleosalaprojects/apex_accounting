<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum PeriodStatus: string implements HasLabel
{
    case Open = 'open';
    case Closed = 'closed';   // re-openable by admin
    case Locked = 'locked';   // year-end closed, never reopens

    public function getLabel(): string
    {
        return ucfirst($this->value);
    }
}
