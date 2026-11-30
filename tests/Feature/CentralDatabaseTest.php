<?php

use Arzcode\InfinitoOnboarding\InfinitoOnboardingPlugin;
use Arzcode\InfinitoOnboarding\Livewire\TourOverlay;
use Arzcode\InfinitoOnboarding\Models\Tour;
use Arzcode\InfinitoOnboarding\Models\TourCompletion;
use Arzcode\InfinitoOnboarding\Models\TourEvent;
use Arzcode\InfinitoOnboarding\Models\TourStep;
use Arzcode\InfinitoOnboarding\Support\TourResolver;
use Arzcode\InfinitoOnboarding\Support\UserData;
use Arzcode\InfinitoOnboarding\Tests\Fixtures\User;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Support\Facades\DB;

describe('central connection', function (): void {
    beforeEach(function (): void {
        config()->set('database.connections.central', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        config()->set('infinito-onboarding.connection', 'central');

        $migration = include __DIR__ . '/../../database/migrations/create_onboarding_tables.php.stub';
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection($migration->getConnection());
        $migration->up();
        DB::setDefaultConnection($default);
    });

    afterEach(function (): void {
        DB::purge('central');
    });

    it('points the migration at the configured connection', function (): void {
        $migration = include __DIR__ . '/../../database/migrations/create_onboarding_tables.php.stub';

        expect($migration->getConnection())->toBe('central');
    });

    it('keeps every model on the configured connection', function (): void {
        expect([new Tour, new TourStep, new TourCompletion, new TourEvent])
            ->each(fn ($model) => $model->getConnectionName()->toBe('central'));
    });

    it('reads and writes tours on the central database, not the default one', function (): void {
        Tour::factory()->create(['key' => 'central']);

        expect(DB::connection('central')->table('onboarding_tours')->count())->toBe(1)
            ->and(DB::table('onboarding_tours')->count())->toBe(0);
    });

    it('runs package transactions on the central connection', function (): void {
        $tour = Tour::factory()->create();
        TourCompletion::query()->create(['tour_id' => $tour->id, 'user_id' => '5', 'seen_version' => '1', 'completed_at' => now()]);

        expect(app(UserData::class)->forget(5)['completions'])->toBe(1)
            ->and(DB::connection('central')->table('onboarding_tour_completions')->count())->toBe(0);
    });
});

describe('custom tenant resolver', function (): void {
    beforeEach(function (): void {
        $this->tenant = '42';
        Filament::setCurrentPanel(
            Panel::make()->id('centers')->path('centers')
                ->plugin(InfinitoOnboardingPlugin::make()->tenant(fn (): string => $this->tenant)),
        );
    });

    it('resolves the tenant through the plugin closure', function (): void {
        expect(TourOverlay::currentTenantId())->toBe('42');
    });

    it('treats an empty resolved tenant as no tenant', function (): void {
        $this->tenant = '';

        expect(TourOverlay::currentTenantId())->toBeNull();
    });

    it('keeps seen-state separate for the same user id in two tenants', function (): void {
        $user = User::factory()->create();
        $tour = Tour::factory()->create(['route_pattern' => 'centers*']);

        TourCompletion::query()->create([
            'tour_id' => $tour->id,
            'user_id' => (string) $user->getKey(),
            'tenant_id' => TourOverlay::currentTenantId(),
            'seen_version' => $tour->version,
            'completed_at' => now(),
        ]);

        $resolver = app(TourResolver::class);

        expect($resolver->resolveFor($user, 'centers', '42'))->toBeNull()
            ->and($resolver->resolveFor($user, 'centers', '7')?->id)->toBe($tour->id);
    });
});
