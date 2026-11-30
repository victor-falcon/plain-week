<?php

namespace App\Enums;

enum TaskColor: string
{
    case None = 'none';
    case Pink = 'pink';
    case Yellow = 'yellow';
    case Black = 'black';
    case Grey = 'grey';
    case Cornflower = 'cornflower';
    case Mango = 'mango';
    case Green = 'green';
    case Lilac = 'lilac';

    /**
     * Whether the color can have a label name (every color but `none`).
     */
    public function isLabel(): bool
    {
        return $this !== self::None;
    }

    /**
     * The color's English name ("Pink"), the name a label has until the user renames it. Mirrors the client's English
     * `planner.color*` strings.
     */
    public function defaultName(): string
    {
        return match ($this) {
            self::None => 'No color',
            self::Pink => 'Pink',
            self::Yellow => 'Yellow',
            self::Black => 'Black',
            self::Grey => 'Grey',
            self::Cornflower => 'Cornflower',
            self::Mango => 'Mango',
            self::Green => 'Green',
            self::Lilac => 'Lilac',
        };
    }
}
