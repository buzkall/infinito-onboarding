<?php

namespace Arzcode\InfinitoOnboarding\Tests\Fixtures;

use Filament\Support\Contracts\HasLabel;

enum Role: string implements HasLabel
{
    case Admin = 'admin';
    case Teacher = 'teacher';

    public function getLabel(): string
    {
        return match ($this) {
            self::Admin => 'Administrator',
            self::Teacher => 'Teacher',
        };
    }
}
