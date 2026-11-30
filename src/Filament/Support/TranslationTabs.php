<?php

namespace Arzcode\InfinitoOnboarding\Filament\Support;

use Arzcode\InfinitoOnboarding\Support\Locales;
use Closure;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * Builds a tab group with one tab per authoring locale: the default locale
 * first, holding the base fields passed as $default (they write the base
 * columns), then one tab per extra locale.
 *
 * $fields maps attribute name → closure(string $statePath, string $locale)
 * returning the field to render for that attribute; state paths are
 * `translations.{locale}.{attribute}` so the JSON column round-trips.
 *
 * Returns an empty array when only one locale is configured: callers keep
 * their base fields in place, so the form stays untouched in single-language
 * apps.
 */
class TranslationTabs
{
    /**
     * @param  array<string, Closure(string $statePath, string $locale): Component>  $fields
     * @param  array<int, Component>  $default
     * @return array<int, Component>
     */
    public static function make(array $fields, array $default = []): array
    {
        if (! Locales::isMultilingual()) {
            return [];
        }

        $tabs = [];

        if ($default !== []) {
            $tabs[] = Tab::make(Locales::default())
                ->label(Locales::label(Locales::default()))
                ->schema($default);
        }

        foreach (Locales::extra() as $locale) {
            $tabs[] = Tab::make($locale)
                ->label(Locales::label($locale))
                ->schema(collect($fields)
                    ->map(fn (Closure $factory, string $attribute): Component => $factory("translations.{$locale}.{$attribute}", $locale))
                    ->values()
                    ->all());
        }

        return [
            Tabs::make('translations')
                ->label(__('infinito-onboarding::onboarding.translations.heading'))
                ->columnSpanFull()
                ->tabs($tabs),
        ];
    }
}
