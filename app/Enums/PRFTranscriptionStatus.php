<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum PRFTranscriptionStatus: int implements HasLabel, HasColor
{
    case NOT_STARTED = 1;
    case RUNNING = 2;
    case SUCCEEDED = 3;
    case FAILED = 4;

    public function getLabel(): string
    {
        return match ($this) {
            self::NOT_STARTED => 'Not Started',
            self::RUNNING => 'Running',
            self::FAILED => 'Failed',
            self::SUCCEEDED => 'Succeeded',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::NOT_STARTED => 'gray',
            self::RUNNING => 'warning',
            self::SUCCEEDED => 'success',
            self::FAILED => 'danger',
        };
    }

    public static function getElements(): array
    {
        return [
            self::NOT_STARTED,
            self::RUNNING,
            self::FAILED,
            self::SUCCEEDED,
        ];
    }

    public static function fromValue(string $value): self
    {
        return match ($value) {
            'NotStarted' => self::NOT_STARTED,
            'Running' => self::RUNNING,
            'Failed' => self::FAILED,
            'Succeeded' => self::SUCCEEDED,
        };
    }

    public static function getOptions(): array
    {
        return [
            self::NOT_STARTED->value => 'Not Started',
            self::RUNNING->value => 'Running',
            self::FAILED->value => 'Failed',
            self::SUCCEEDED->value => 'Succeeded',
        ];
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
