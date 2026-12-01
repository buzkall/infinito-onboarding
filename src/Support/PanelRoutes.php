<?php

namespace Arzcode\InfinitoOnboarding\Support;

use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Support\Str;

/**
 * Lists the GET routes registered under a panel's path, as pattern
 * suggestions for the route_pattern field.
 */
class PanelRoutes
{
    /**
     * Patterns of every panel that registers the plugin, since a tour managed
     * in one panel can run in another. The current panel's come first.
     *
     * @return list<string>
     */
    public static function patterns(): array
    {
        $current = Filament::getCurrentPanel();

        $patterns = collect(Filament::getPanels())
            ->filter(fn (Panel $panel): bool => $panel->hasPlugin('infinito-onboarding'))
            ->sortBy(fn (Panel $panel): int => $panel->getId() === $current?->getId() ? 0 : 1)
            ->flatMap(fn (Panel $panel): array => static::patternsFor($panel))
            ->unique()
            ->all();

        return array_values($patterns);
    }

    /**
     * @return array<int, string>
     */
    public static function patternsFor(?Panel $panel): array
    {
        if (! $panel instanceof Panel) {
            return [];
        }

        $prefix = trim($panel->getPath(), '/');

        return collect(Router::getRoutes()->getRoutes())
            ->filter(fn (Route $route): bool => in_array('GET', $route->methods(), true))
            ->map(fn (Route $route): string => trim($route->uri(), '/'))
            ->filter(fn (string $uri): bool => $prefix === '' || $uri === $prefix || Str::startsWith($uri, $prefix . '/'))
            ->reject(fn (string $uri): bool => Str::contains($uri, ['livewire', 'filament/']))
            ->map(fn (string $uri): string => preg_replace('/\{[^}]+\}/', '*', $uri) ?? $uri)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }
}
