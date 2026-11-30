<?php

use Arzcode\InfinitoOnboarding\Enums\TourMode;
use Arzcode\InfinitoOnboarding\Livewire\TourOverlay;
use Arzcode\InfinitoOnboarding\Models\Tour;
use Arzcode\InfinitoOnboarding\Models\TourCompletion;
use Arzcode\InfinitoOnboarding\Models\TourEvent;
use Arzcode\InfinitoOnboarding\Models\TourStep;
use Arzcode\InfinitoOnboarding\Tests\Fixtures\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

it('renders the tour payload when a tour resolves', function (): void {
    $tour = Tour::factory()->create(['key' => 'orders-export', 'version' => '2']);
    TourStep::factory()->for($tour)->create(['title' => 'Export your orders', 'target' => 'export-btn']);

    Livewire::test(TourOverlay::class, ['tourId' => $tour->id])
        ->assertSet('tourId', $tour->id)
        ->assertSeeHtml('x-data="infinitoOnboardingTour(')
        ->assertSeeHtml('data-tour-key="orders-export"')
        ->assertSee('Export your orders')
        ->assertSee('export-btn');
});

it('resolves the tour itself when mounted without an id', function (): void {
    $tour = Tour::factory()->forRoute('admin*')->create();

    Livewire::withQueryParams([])
        ->test(TourOverlay::class, ['path' => 'admin/orders'])
        ->assertSet('tourId', $tour->id);
});

it('renders nothing but an empty wrapper when no tour resolves', function (): void {
    Livewire::test(TourOverlay::class, ['path' => 'admin'])
        ->assertSet('tourId', null)
        ->assertDontSeeHtml('x-data="infinitoOnboardingTour(');
});

it('markCompleted() writes exactly one completion row stamped with the current version', function (): void {
    $tour = Tour::factory()->create(['version' => '3.1']);

    Livewire::test(TourOverlay::class, ['tourId' => $tour->id])->call('markCompleted');

    expect(TourCompletion::count())->toBe(1);

    $completion = TourCompletion::first();

    expect($completion->tour_id)->toBe($tour->id)
        ->and($completion->user_id)->toBe((string) $this->user->id)
        ->and($completion->tenant_id)->toBe('')
        ->and($completion->seen_version)->toBe('3.1')
        ->and($completion->completed_at)->not->toBeNull()
        ->and($completion->dismissed_at)->toBeNull();
});

it('markCompleted() twice does not violate the unique constraint', function (): void {
    $tour = Tour::factory()->create();

    $component = Livewire::test(TourOverlay::class, ['tourId' => $tour->id]);
    $component->call('markCompleted');
    $component->call('markCompleted');
    $component->call('markDismissed');

    expect(TourCompletion::count())->toBe(1);
});

it('markDismissed() stamps dismissed_at', function (): void {
    $tour = Tour::factory()->create();

    Livewire::test(TourOverlay::class, ['tourId' => $tour->id])->call('markDismissed');

    expect(TourCompletion::first()->dismissed_at)->not->toBeNull()
        ->and(TourCompletion::first()->completed_at)->toBeNull();
});

it('does not resolve the same tour again once completed', function (): void {
    $tour = Tour::factory()->create();

    Livewire::test(TourOverlay::class, ['tourId' => $tour->id])->call('markCompleted');

    Livewire::test(TourOverlay::class, ['path' => 'admin'])->assertSet('tourId', null);
});

it('never persists seen-state in preview mode', function (): void {
    $tour = Tour::factory()->create();

    Livewire::test(TourOverlay::class, ['tourId' => $tour->id, 'preview' => true])->call('markCompleted');

    expect(TourCompletion::count())->toBe(0);
});

it('scopes completions to the given tenant', function (): void {
    $tour = Tour::factory()->create();

    Livewire::test(TourOverlay::class, ['tourId' => $tour->id, 'tenantId' => 'acme'])->call('markCompleted');

    expect(TourCompletion::first()->tenant_id)->toBe('acme');
});

it('resolves tenant-scoped tours for the current tenant', function (): void {
    $tour = Tour::factory()->forTenant('acme')->create();

    Livewire::test(TourOverlay::class, ['path' => 'admin', 'tenantId' => 'acme'])->assertSet('tourId', $tour->id);
    Livewire::test(TourOverlay::class, ['path' => 'admin', 'tenantId' => 'globex'])->assertSet('tourId', null);
});

it('does not resolve a global tour again once completed within a tenant', function (): void {
    $tour = Tour::factory()->create();

    Livewire::test(TourOverlay::class, ['tourId' => $tour->id, 'tenantId' => 'acme'])->call('markCompleted');

    Livewire::test(TourOverlay::class, ['path' => 'admin', 'tenantId' => 'acme'])->assertSet('tourId', null);
});

it('strips unsafe markup from step bodies in the payload', function (): void {
    $tour = Tour::factory()->create();
    TourStep::factory()->for($tour)->create(['body' => '<p>Hello</p><script>alert(1)</script><img src="x" onerror="alert(1)">']);

    $body = TourOverlay::payloadFor($tour->load('steps'))['steps'][0]['body'];

    expect($body)->toContain('<p>Hello</p>')
        ->not->toContain('<script')
        ->not->toContain('onerror');
});

it('caps the analytics events a user can record per minute', function (): void {
    config(['infinito-onboarding.analytics.max_events_per_minute' => 2]);
    $tour = Tour::factory()->create();

    Livewire::test(TourOverlay::class, ['tourId' => $tour->id])
        ->call('track', 'view')
        ->call('track', 'view')
        ->call('track', 'view');

    expect(TourEvent::count())->toBe(2);
});

it('ignores unauthenticated users', function (): void {
    auth()->logout();
    Tour::factory()->create();

    Livewire::test(TourOverlay::class, ['path' => 'admin'])->assertSet('tourId', null);
});

describe('preview flag', function (): void {
    it('is ignored for users that are not authorised', function (): void {
        $tour = Tour::factory()->create();
        TourCompletion::factory()->for($tour)->create(['user_id' => $this->user->id, 'seen_version' => '1']);

        Livewire::withQueryParams(['onboarding-preview' => '1'])
            ->test(TourOverlay::class, ['path' => 'admin'])
            ->assertSet('tourId', null)
            ->assertSet('preview', false);
    });

    it('forces the resolved tour for authorised users regardless of seen-state', function (): void {
        $this->user->update(['roles' => ['tour-author']]);
        $tour = Tour::factory()->create();
        TourCompletion::factory()->for($tour)->create(['user_id' => $this->user->id, 'seen_version' => '1']);

        Livewire::withQueryParams(['onboarding-preview' => '1'])
            ->test(TourOverlay::class, ['path' => 'admin'])
            ->assertSet('tourId', $tour->id)
            ->assertSet('preview', true);
    });

    it('loads a specific draft tour by key for authorised users', function (): void {
        $this->user->update(['roles' => ['tour-author']]);
        $draft = Tour::factory()->unpublished()->forRoute('somewhere/else')->create(['key' => 'draft']);

        Livewire::withQueryParams(['onboarding-preview' => 'draft'])
            ->test(TourOverlay::class, ['path' => 'admin'])
            ->assertSet('tourId', $draft->id)
            ->assertSet('preview', true);
    });
});

describe('replay', function (): void {
    it('replays a tour the user already completed', function (): void {
        $tour = Tour::factory()->create(['route_pattern' => 'admin']);
        TourCompletion::factory()->for($tour)->create(['user_id' => $this->user->id, 'seen_version' => '1']);

        Livewire::test(TourOverlay::class, ['path' => 'admin'])
            ->assertSet('tourId', null)
            ->dispatch('infinito-onboarding:replay')
            ->assertSet('tourId', $tour->id)
            ->assertSet('runs', 1)
            ->assertSeeHtml('wire:key="io-tour-' . $tour->id . '-1-1"')
            ->dispatch('infinito-onboarding:replay')
            ->assertSeeHtml('wire:key="io-tour-' . $tour->id . '-1-2"');
    });

    it('only replays a tour the user may see on this page', function (): void {
        Tour::factory()->create(['route_pattern' => 'admin/orders']);
        Tour::factory()->create(['route_pattern' => 'admin', 'published_at' => null]);
        Tour::factory()->create(['route_pattern' => 'admin', 'audience' => ['roles' => ['nobody']]]);

        Livewire::test(TourOverlay::class, ['path' => 'admin'])
            ->dispatch('infinito-onboarding:replay')
            ->assertSet('tourId', null)
            ->assertSet('runs', 0);
    });

    it('never replays changelogs or hints', function (TourMode $mode): void {
        Tour::factory()->create(['route_pattern' => 'admin', 'mode' => $mode]);

        expect(TourOverlay::replayableTourFor($this->user, 'admin', null))->toBeNull();
    })->with([TourMode::Changelog, TourMode::Hint]);

    it('records the seen-state again when a replay ends', function (): void {
        $tour = Tour::factory()->create(['route_pattern' => 'admin']);
        TourCompletion::factory()->for($tour)->create(['user_id' => $this->user->id, 'seen_version' => '1', 'completed_at' => now()->subDay()]);

        Livewire::test(TourOverlay::class, ['path' => 'admin'])
            ->dispatch('infinito-onboarding:replay')
            ->call('markDismissed');

        expect(TourCompletion::query()->where('tour_id', $tour->id)->count())->toBe(1)
            ->and(TourCompletion::query()->where('tour_id', $tour->id)->first()?->dismissed_at)->not->toBeNull();
    });
});
