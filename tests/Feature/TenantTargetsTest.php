<?php

use Arzcode\InfinitoOnboarding\Enums\TourMode;
use Arzcode\InfinitoOnboarding\Filament\Resources\TourResource;
use Arzcode\InfinitoOnboarding\InfinitoOnboardingPlugin;
use Arzcode\InfinitoOnboarding\Livewire\TourOverlay;
use Arzcode\InfinitoOnboarding\Livewire\TourRecorder;
use Arzcode\InfinitoOnboarding\Models\Tour;
use Arzcode\InfinitoOnboarding\Support\TenantTargets;
use Arzcode\InfinitoOnboarding\Support\TourResolver;
use Arzcode\InfinitoOnboarding\Tests\Fixtures\User;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Http\Request;

beforeEach(function (): void {
    $this->tenant = '3';
    $this->scopeAuthoring = false;

    $this->usePanel = function (): void {
        Filament::setCurrentPanel(
            Panel::make()->id('centers')->path('centers')->plugin(
                InfinitoOnboardingPlugin::make()
                    ->tenant(fn (): string => $this->tenant, scopeAuthoring: $this->scopeAuthoring)
                    ->tenantOptions(fn (): array => [1 => 'North', 3 => 'South', 7 => 'East'])
                    ->tenantGroups(fn (): array => [
                        'ca' => ['label' => 'Catalan', 'tenants' => [1, 3]],
                        'es' => ['label' => 'Spanish', 'tenants' => [7]],
                    ]),
            ),
        );
    };

    ($this->usePanel)();
    $this->user = User::factory()->create();
});

describe('tenant id', function (): void {
    it('keeps tenant 0 as a real tenant', function (mixed $tenant, ?string $expected): void {
        expect(InfinitoOnboardingPlugin::make()->tenant(fn (): mixed => $tenant)->getTenantId())->toBe($expected);
    })->with([
        'integer zero' => [0, '0'],
        'string zero' => ['0', '0'],
        'empty string' => ['', null],
        'null' => [null, null],
    ]);
});

describe('matching', function (): void {
    it('lets every tenant through when no tenant or group is targeted', function (): void {
        expect(app(TenantTargets::class)->allows([], '3'))->toBeTrue()
            ->and(app(TenantTargets::class)->allows(['roles' => ['admin']], null))->toBeTrue();
    });

    it('matches a tenant picked individually', function (): void {
        $targets = app(TenantTargets::class);

        expect($targets->allows(['tenants' => ['3']], '3'))->toBeTrue()
            ->and($targets->allows(['tenants' => ['3']], '1'))->toBeFalse();
    });

    it('matches every tenant of a picked group', function (): void {
        $targets = app(TenantTargets::class);

        expect($targets->allows(['tenant_groups' => ['ca']], '1'))->toBeTrue()
            ->and($targets->allows(['tenant_groups' => ['ca']], '7'))->toBeFalse()
            ->and($targets->allows(['tenant_groups' => ['unknown']], '1'))->toBeFalse();
    });

    it('accepts a collection of tenants in a group', function (): void {
        $targets = app(TenantTargets::class)->setGroups(fn (): array => [
            'es' => ['label' => 'Spanish', 'tenants' => collect([1, 4])],
        ]);

        expect($targets->allows(['tenant_groups' => ['es']], '4'))->toBeTrue()
            ->and($targets->allows(['tenant_groups' => ['es']], '7'))->toBeFalse();
    });

    it('combines tenants and groups as a union', function (): void {
        expect(app(TenantTargets::class)->allows(['tenants' => ['7'], 'tenant_groups' => ['ca']], '7'))->toBeTrue();
    });

    it('never shows a targeted tour outside a tenant', function (): void {
        expect(app(TenantTargets::class)->allows(['tenants' => ['3']], null))->toBeFalse();
    });

    it('exposes the options and group labels for the resource', function (): void {
        $targets = app(TenantTargets::class);

        expect($targets->options())->toBe(['1' => 'North', '3' => 'South', '7' => 'East'])
            ->and($targets->groupOptions())->toBe(['ca' => 'Catalan', 'es' => 'Spanish']);
    });
});

describe('resolving', function (): void {
    it('only resolves a targeted tour in the targeted tenants', function (): void {
        $tour = Tour::factory()->create(['route_pattern' => 'centers', 'audience' => ['tenant_groups' => ['es']]]);
        $resolver = app(TourResolver::class);

        expect($resolver->resolveFor($this->user, 'centers', '7')?->id)->toBe($tour->id)
            ->and($resolver->resolveFor($this->user, 'centers', '3'))->toBeNull();
    });

    it('keeps tenant-owned tours exclusive to their tenant', function (): void {
        Tour::factory()->forTenant('1')->create(['route_pattern' => 'centers', 'audience' => ['tenants' => ['3']]]);

        expect(app(TourResolver::class)->resolveFor($this->user, 'centers', '3'))->toBeNull();
    });

    it('applies the targets to the changelog badge', function (): void {
        Tour::factory()->create(['mode' => TourMode::Changelog, 'audience' => ['tenants' => ['1']]]);
        $resolver = app(TourResolver::class);

        expect($resolver->unseenFor($this->user, '1', TourMode::Changelog))->toHaveCount(1)
            ->and($resolver->unseenFor($this->user, '3', TourMode::Changelog))->toHaveCount(0);
    });

    it('stores targets from the fluent builder', function (): void {
        $tour = Tour::define('targeted')->step('a', 'A')->forTenants(3)->forTenantGroups('es')->save();

        expect($tour->audience)->toBe(['tenants' => ['3'], 'tenant_groups' => ['es']]);
    });
});

describe('central authoring', function (): void {
    it('manages every tour inside a tenant when authoring is not scoped', function (): void {
        Tour::factory()->forTenant('1')->create(['key' => 'owned']);
        Tour::factory()->create(['key' => 'central']);

        expect(TourOverlay::authoringTenantId())->toBeNull()
            ->and(TourResource::getEloquentQuery()->pluck('key')->sort()->values()->all())->toBe(['central', 'owned']);
    });

    it('saves tours and record-mode drafts as central tours', function (): void {
        $draft = TourRecorder::resolveTourForRequest(Request::create('/centers', 'GET', ['onboarding-record' => 'fresh']));

        expect(TourResource::mutateFormData(['audience' => ['tenants' => ['3']]]))->not->toHaveKey('tenant_id')
            ->and($draft->tenant_id)->toBeNull();
    });

    it('keeps the tenant for seen-state while authoring is central', function (): void {
        expect(TourOverlay::currentTenantId())->toBe('3');
    });

    it('scopes authoring to the tenant by default', function (): void {
        $this->scopeAuthoring = true;
        ($this->usePanel)();

        expect(TourOverlay::authoringTenantId())->toBe('3')
            ->and(TourResource::mutateFormData([])['tenant_id'])->toBe('3');
    });

    it('keeps the targeted tenants when the form is saved', function (): void {
        $data = TourResource::mutateFormData(['audience' => ['tenants' => ['3', ''], 'tenant_groups' => ['es'], 'roles' => []]]);

        expect($data['audience'])->toBe(['tenants' => ['3'], 'tenant_groups' => ['es']]);
    });
});
