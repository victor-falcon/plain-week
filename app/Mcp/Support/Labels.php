<?php

namespace App\Mcp\Support;

use App\Enums\TaskColor;
use App\Models\TaskLabel;
use App\Models\User;

/**
 * The user's task labels: every color but `none`, with the name the user gave it (Settings › Labels) or its English
 * default name. Loaded once, on first use, so a tool that returns many tasks reads them with one query.
 */
final class Labels
{
    /**
     * Custom names by color value; null until loaded.
     *
     * @var array<string, string>|null
     */
    private ?array $custom = null;

    public function __construct(private readonly User $user) {}

    /**
     * Every label in picker order: `color`, `name` (the user's, or the default) and `custom` (whether the user named it).
     *
     * @return list<array{color: string, name: string, custom: bool}>
     */
    public function all(): array
    {
        $labels = [];

        foreach (TaskColor::cases() as $color) {
            if ($color->isLabel()) {
                $custom = $this->customNames()[$color->value] ?? null;
                $labels[] = ['color' => $color->value, 'name' => $custom ?? $color->defaultName(), 'custom' => $custom !== null];
            }
        }

        return $labels;
    }

    /**
     * The label name of a color, or null for `none` (or a value that is not a color).
     */
    public function name(string $color): ?string
    {
        $color = TaskColor::tryFrom($color);

        if ($color === null || ! $color->isLabel()) {
            return null;
        }

        return $this->customNames()[$color->value] ?? $color->defaultName();
    }

    /**
     * @return array<string, string>
     */
    private function customNames(): array
    {
        if ($this->custom !== null) {
            return $this->custom;
        }

        $this->custom = [];

        foreach ($this->user->taskLabels()->get() as $label) {
            /** @var TaskLabel $label */
            // Trimmed and with single spaces, like the client's `normalizeLabelName`; empty means the default name.
            $name = trim((string) preg_replace('/\s+/u', ' ', $label->name));

            if ($name !== '' && $label->color->isLabel()) {
                $this->custom[$label->color->value] = $name;
            }
        }

        return $this->custom;
    }
}
