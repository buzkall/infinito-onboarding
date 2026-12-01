<?php

use Arzcode\InfinitoOnboarding\Enums\TargetType;
use Arzcode\InfinitoOnboarding\Enums\TourMode;
use Arzcode\InfinitoOnboarding\Filament\Resources\TourResource;
use Arzcode\InfinitoOnboarding\Filament\Resources\TourResource\Pages\CreateTour;
use Arzcode\InfinitoOnboarding\Filament\Resources\TourResource\Pages\EditTour;
use Arzcode\InfinitoOnboarding\Filament\Resources\TourResource\Pages\ListTours;
use Arzcode\InfinitoOnboarding\Filament\Resources\TourResource\RelationManagers\StepsRelationManager;
use Arzcode\InfinitoOnboarding\InfinitoOnboardingPlugin;
use Arzcode\InfinitoOnboarding\Models\Tour;
use Arzcode\InfinitoOnboarding\Models\TourCompletion;
use Arzcode\InfinitoOnboarding\Models\TourStep;
use Arzcode\InfinitoOnboarding\Support\PanelRoutes;
use Arzcode\InfinitoOnboarding\Tests\Fixtures\Role;
use Arzcode\InfinitoOnboarding\Tests\Fixtures\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->author = User::factory()->create(['roles' => ['tour-author']]);
    $this->viewer = User::factory()->create();
});

it('registers the resource only when ->resource() is enabled', function (): void {
    expect(Filament::getPanel('admin')->getResources())->toContain(TourResource::class);

    $panel = Panel::make()->id('bare')->path('bare')->plugin(InfinitoOnboardingPlugin::make());

    expect($panel->getResources())->not->toContain(TourResource::class);
});

it('is labelled Tours in the navigation and the table', function (string $locale): void {
    app()->setLocale($locale);

    expect(TourResource::getNavigationLabel())->toBe('Tours')
        ->and(TourResource::getPluralModelLabel())->toBe('Tours');
})->with(['en', 'es', 'ca']);

it('is gated behind the plugin authorize closure', function (): void {
    $this->actingAs($this->viewer);
    expect(TourResource::canAccess())->toBeFalse();
    $this->actingAs($this->viewer)->get(TourResource::getUrl('index'))->assertForbidden();

    $this->actingAs($this->author);
    expect(TourResource::canAccess())->toBeTrue();
    $this->actingAs($this->author)->get(TourResource::getUrl('index'))->assertOk();
});

it('lists tours with their counts', function (): void {
    $tour = Tour::factory()->create(['name' => 'Orders export', 'key' => 'orders-export']);
    TourStep::factory()->for($tour)->count(2)->create();
    TourCompletion::factory()->for($tour)->count(3)->create();

    $this->actingAs($this->author);

    Livewire::test(ListTours::class)
        ->assertCanSeeTableRecords([$tour])
        ->assertSee('Orders export')
        ->assertSee('orders-export')
        ->assertTableColumnStateSet('steps_count', 2, $tour)
        ->assertTableColumnStateSet('completions_count', 3, $tour);
});

it('creates a tour from the form and derives the key from the name', function (): void {
    $this->actingAs($this->author);

    Livewire::test(CreateTour::class)
        ->fillForm([
            'name' => 'What is new in Q3',
            'mode' => TourMode::Tour->value,
            'version' => '2.0',
            'route_pattern' => 'admin/orders*',
            'is_published' => true,
            'audience' => ['roles' => ['admin']],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $tour = Tour::query()->where('key', 'what-is-new-in-q3')->first();

    expect($tour)->not->toBeNull()
        ->and($tour->version)->toBe('2.0')
        ->and($tour->route_pattern)->toBe('admin/orders*')
        ->and($tour->published_at)->not->toBeNull()
        ->and($tour->audience)->toBe(['roles' => ['admin']]);
});

it('validates the key is unique and alpha-dash', function (): void {
    Tour::factory()->create(['key' => 'taken']);
    $this->actingAs($this->author);

    Livewire::test(CreateTour::class)
        ->fillForm(['name' => 'x', 'key' => 'taken'])
        ->call('create')
        ->assertHasFormErrors(['key' => 'unique']);

    Livewire::test(CreateTour::class)
        ->fillForm(['name' => 'x', 'key' => 'not valid!'])
        ->call('create')
        ->assertHasFormErrors(['key']);
});

it('edits a tour and can unpublish it through the toggle', function (): void {
    $tour = Tour::factory()->create();
    $this->actingAs($this->author);

    Livewire::test(EditTour::class, ['record' => $tour->getRouteKey()])
        ->assertFormSet(['is_published' => true])
        ->fillForm(['is_published' => false, 'version' => '3'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($tour->refresh()->published_at)->toBeNull()
        ->and($tour->version)->toBe('3');
});

it('has a preview action pointing at the route with the preview flag', function (): void {
    $tour = Tour::factory()->forRoute('admin/orders*')->create(['key' => 'orders']);
    $this->actingAs($this->author);

    expect($tour->getPreviewUrl())->toBe(url('admin/orders') . '?onboarding-preview=orders');

    Livewire::test(ListTours::class)
        ->assertTableActionExists('preview')
        ->assertTableActionHasUrl('preview', $tour->getPreviewUrl(), $tour);
});

it('falls back to the panel root for tours without a route pattern', function (): void {
    $tour = Tour::factory()->create(['key' => 'everywhere']);

    expect($tour->getPreviewUrl())->toBe(url('admin') . '?onboarding-preview=everywhere');
});

describe('page URL', function (): void {
    beforeEach(function (): void {
        $this->usePageUrl = function (?Closure $callback): void {
            Filament::setCurrentPanel(
                Panel::make()->id('central')->path('central')->plugin(InfinitoOnboardingPlugin::make()->pageUrl($callback)),
            );
        };
        $this->tour = Tour::factory()->forRoute('teacher/configuration')->create(['key' => 'config']);
    });

    it('opens preview and record mode on the host the plugin returns', function (): void {
        ($this->usePageUrl)(fn (string $path, Tour $tour): string => "https://center.test/{$path}?tour={$tour->id}");

        expect($this->tour->getRecordUrl())->toBe("https://center.test/teacher/configuration?tour={$this->tour->id}&onboarding-record=config")
            ->and($this->tour->getPreviewUrl())->toBe("https://center.test/teacher/configuration?tour={$this->tour->id}&onboarding-preview=config");
    });

    it('keeps the default URL when the plugin returns null', function (): void {
        ($this->usePageUrl)(fn (): null => null);

        expect($this->tour->getRecordUrl())->toBe(url('teacher/configuration') . '?onboarding-record=config');
    });
});

describe('record mode actions', function (): void {
    it('builds record URLs from the route pattern or a given path', function (): void {
        $tour = Tour::factory()->forRoute('admin/orders*')->create(['key' => 'orders']);

        expect($tour->getRecordUrl())->toBe(url('admin/orders') . '?onboarding-record=orders')
            ->and($tour->getRecordUrl('admin/orders/5/edit?tab=items'))->toBe(url('admin/orders/5/edit') . '?tab=items&onboarding-record=orders');
    });

    it('knows whether the route pattern names a single page', function (?string $pattern, bool $single): void {
        expect(Tour::factory()->make(['route_pattern' => $pattern])->hasSinglePageRoute())->toBe($single);
    })->with([
        'no pattern' => [null, true],
        'exact page' => ['admin/orders', true],
        'trailing wildcard' => ['admin/orders*', true],
        'wildcard in the middle' => ['admin/orders/*/edit', false],
        'several patterns' => ['admin/orders*, admin/invoices*', false],
    ]);

    it('normalises page paths and full URLs of this app', function (): void {
        expect(Tour::normalisePagePath('/admin/orders/'))->toBe('admin/orders')
            ->and(Tour::normalisePagePath(url('admin/orders') . '?tab=items'))->toBe('admin/orders?tab=items')
            ->and(Tour::normalisePagePath('https://evil.test/admin'))->toBeNull()
            ->and(Tour::normalisePagePath('//evil.test/admin'))->toBeNull()
            ->and(Tour::normalisePagePath('admin/orders/*/edit'))->toBeNull();
    });

    it('links straight to record mode when the route names a single page', function (): void {
        $tour = Tour::factory()->forRoute('admin/orders*')->create(['key' => 'orders']);
        $this->actingAs($this->author);

        Livewire::test(ListTours::class)
            ->assertTableActionHasUrl('recordSteps', $tour->getRecordUrl(), $tour);

        Livewire::test(EditTour::class, ['record' => $tour->getRouteKey()])
            ->assertActionHasUrl('recordSteps', $tour->getRecordUrl());

        Livewire::test(StepsRelationManager::class, ['ownerRecord' => $tour, 'pageClass' => EditTour::class])
            ->assertTableActionHasUrl('recordSteps', $tour->getRecordUrl());
    });

    it('asks for the page when the route pattern matches several pages', function (): void {
        $tour = Tour::factory()->forRoute('admin/orders/*/edit')->create(['key' => 'order-edit']);
        $this->actingAs($this->author);

        Livewire::test(EditTour::class, ['record' => $tour->getRouteKey()])
            ->mountAction('recordSteps')
            ->assertActionDataSet(['path' => 'admin/orders'])
            ->setActionData(['path' => 'admin/orders/*/edit'])
            ->callMountedAction()
            ->assertHasActionErrors(['path'])
            ->setActionData(['path' => url('admin/orders/5/edit')])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertRedirect(url('admin/orders/5/edit') . '?onboarding-record=order-edit');
    });

    it('creates a draft tour and opens record mode on it', function (): void {
        $this->actingAs($this->author);

        Livewire::test(ListTours::class)
            ->callAction('recordNewTour', data: ['name' => 'Orders Q3', 'key' => 'orders-q3', 'path' => '/admin/orders'])
            ->assertHasNoActionErrors()
            ->assertRedirect(url('admin/orders') . '?onboarding-record=orders-q3');

        $tour = Tour::query()->where('key', 'orders-q3')->sole();

        expect($tour->name)->toBe('Orders Q3')
            ->and($tour->route_pattern)->toBe('admin/orders')
            ->and($tour->published_at)->toBeNull()
            ->and($tour->is_active)->toBeTrue();
    });

    it('validates the new tour key and page', function (): void {
        Tour::factory()->create(['key' => 'taken']);
        $this->actingAs($this->author);

        Livewire::test(ListTours::class)
            ->callAction('recordNewTour', data: ['name' => 'Taken', 'key' => 'taken', 'path' => 'https://evil.test/admin'])
            ->assertHasActionErrors(['key' => 'unique', 'path']);

        expect(Tour::count())->toBe(1);
    });
});

it('resets seen-state through the table action', function (): void {
    $tour = Tour::factory()->create();
    TourCompletion::factory()->for($tour)->count(2)->create();
    TourCompletion::factory()->create();
    $this->actingAs($this->author);

    Livewire::test(ListTours::class)
        ->callTableAction('resetSeenState', $tour)
        ->assertNotified();

    expect($tour->completions()->count())->toBe(0)
        ->and(TourCompletion::count())->toBe(1);
});

describe('steps relation manager', function (): void {
    it('lists steps ordered and creates new steps at the end', function (): void {
        $tour = Tour::factory()->create();
        TourStep::factory()->for($tour)->order(1)->create(['title' => 'First']);
        $this->actingAs($this->author);

        $manager = Livewire::test(StepsRelationManager::class, [
            'ownerRecord' => $tour,
            'pageClass' => EditTour::class,
        ]);

        $manager
            ->assertCanSeeTableRecords($tour->steps)
            ->callTableAction('create', data: [
                'title' => 'Second',
                'target_type' => TargetType::DataTour->value,
                'target' => 'export-btn',
                'body' => '<p>Click here</p>',
                'placement' => 'bottom',
            ])
            ->assertHasNoTableActionErrors();

        $second = TourStep::query()->where('title', 'Second')->first();

        expect($second->order)->toBe(2)
            ->and($second->target_type)->toBe(TargetType::DataTour)
            ->and($tour->steps()->pluck('title')->all())->toBe(['First', 'Second']);
    });

    it('requires a target unless the step is untargeted', function (): void {
        $tour = Tour::factory()->create();
        $this->actingAs($this->author);

        $manager = Livewire::test(StepsRelationManager::class, [
            'ownerRecord' => $tour,
            'pageClass' => EditTour::class,
        ]);

        $manager
            ->callTableAction('create', data: ['title' => 'Missing target', 'target_type' => 'css', 'target' => null, 'placement' => 'auto'])
            ->assertHasTableActionErrors(['target' => 'required']);

        Livewire::test(StepsRelationManager::class, ['ownerRecord' => $tour, 'pageClass' => EditTour::class])
            ->callTableAction('create', data: ['title' => 'Centred', 'target_type' => 'none', 'placement' => 'auto'])
            ->assertHasNoTableActionErrors();

        expect(TourStep::query()->where('title', 'Centred')->first()->target_type)->toBe(TargetType::None);
    });

    it('supports drag-and-drop reordering on the order column', function (): void {
        $tour = Tour::factory()->create();
        $a = TourStep::factory()->for($tour)->order(1)->create();
        $b = TourStep::factory()->for($tour)->order(2)->create();
        $this->actingAs($this->author);

        Livewire::test(StepsRelationManager::class, ['ownerRecord' => $tour, 'pageClass' => EditTour::class])
            ->call('reorderTable', [$b->getKey(), $a->getKey()]);

        expect($tour->steps()->pluck('id')->all())->toBe([$b->id, $a->id]);
    });
});

it('suggests the panel routes as wildcard patterns', function (): void {
    $patterns = PanelRoutes::patternsFor(Filament::getPanel('admin'));

    expect($patterns)->toContain('admin')
        ->and($patterns)->toContain('admin/onboarding-tours')
        ->and($patterns)->toContain('admin/onboarding-tours/*/edit')
        ->and(PanelRoutes::patternsFor(null))->toBe([]);
});

it('suggests routes from every panel with the plugin, current panel first', function (): void {
    Route::get('classroom/configuration', fn (): string => '');
    Route::get('backoffice/reports', fn (): string => '');
    // the facade only registers panels before the registry is first resolved
    app(PanelRegistry::class)->register(Panel::make()->id('classroom')->path('classroom')->plugin(InfinitoOnboardingPlugin::make()));
    app(PanelRegistry::class)->register(Panel::make()->id('backoffice')->path('backoffice'));
    Filament::setCurrentPanel(Filament::getPanel('classroom'));

    $patterns = PanelRoutes::patterns();

    expect($patterns[0])->toBe('classroom/configuration')
        ->and($patterns)->toContain('admin/onboarding-tours')
        ->and($patterns)->not->toContain('backoffice/reports');
});

it('strips empty audience criteria and handles the publish toggle when saving', function (): void {
    expect(TourResource::mutateFormData(['is_published' => false, 'published_at' => '2026-01-01', 'audience' => ['roles' => [], 'permissions' => ['']]]))
        ->toMatchArray(['published_at' => null, 'audience' => null])
        ->not->toHaveKey('is_published');

    $data = TourResource::mutateFormData(['is_published' => true, 'published_at' => null, 'audience' => ['roles' => ['admin', ''], 'permissions' => []]]);

    expect($data['published_at'])->not->toBeNull()
        ->and($data['audience'])->toBe(['roles' => ['admin']]);
});

it('stays out of the panel global search', function (): void {
    expect(TourResource::canGloballySearch())->toBeFalse();
});

it('offers bulk delete on the tour and step tables by default', function (): void {
    $tour = Tour::factory()->create();
    $this->actingAs($this->author);

    expect(Livewire::test(ListTours::class)->instance()->getTable()->isSelectionEnabled())->toBeTrue()
        ->and(Livewire::test(StepsRelationManager::class, ['ownerRecord' => $tour, 'pageClass' => EditTour::class])->instance()->getTable()->isSelectionEnabled())->toBeTrue();
});

it('drops bulk actions and row selection when the config turns them off', function (): void {
    config()->set('infinito-onboarding.bulk_actions', false);
    $tour = Tour::factory()->create();
    $this->actingAs($this->author);

    expect(Livewire::test(ListTours::class)->instance()->getTable()->isSelectionEnabled())->toBeFalse()
        ->and(Livewire::test(StepsRelationManager::class, ['ownerRecord' => $tour, 'pageClass' => EditTour::class])->instance()->getTable()->isSelectionEnabled())->toBeFalse();
});

describe('role enum', function (): void {
    it('lists the configured enum cases as role options', function (): void {
        config()->set('infinito-onboarding.role_enum', Role::class);

        expect(TourResource::roleEnumOptions())->toBe(['admin' => 'Administrator', 'teacher' => 'Teacher']);
    });

    it('ignores a role enum that is not a backed enum', function (string $enum): void {
        config()->set('infinito-onboarding.role_enum', $enum);

        expect(TourResource::roleEnumOptions())->toBe([]);
    })->with([
        // named: Pest 4 calls an unnamed [class, string] pair as a static method
        'not an enum' => User::class,
        'missing class' => 'App\Missing\Role',
    ]);

    it('picks roles from a select when an enum is configured', function (): void {
        config()->set('infinito-onboarding.role_enum', Role::class);
        $this->actingAs($this->author);

        Livewire::test(CreateTour::class)
            ->assertFormFieldExists('audience.roles', fn (Field $field): bool => $field instanceof Select && $field->getOptions() === ['admin' => 'Administrator', 'teacher' => 'Teacher'])
            ->fillForm(['name' => 'Roles', 'key' => 'roles', 'mode' => TourMode::Tour, 'version' => '1', 'audience' => ['roles' => ['teacher']]])
            ->call('create')
            ->assertHasNoFormErrors();

        expect(Tour::query()->where('key', 'roles')->first()?->audience)->toBe(['roles' => ['teacher']]);
    });

    it('saves excluded roles from a select when an enum is configured', function (): void {
        config()->set('infinito-onboarding.role_enum', Role::class);
        $this->actingAs($this->author);

        Livewire::test(CreateTour::class)
            ->fillForm(['name' => 'Roles', 'key' => 'roles', 'mode' => TourMode::Tour, 'version' => '1', 'audience' => ['exclude_roles' => ['teacher']]])
            ->call('create')
            ->assertHasNoFormErrors();

        expect(Tour::query()->where('key', 'roles')->first()?->audience)->toBe(['exclude_roles' => ['teacher']]);
    });

    it('keeps free text roles without an enum', function (): void {
        $this->actingAs($this->author);

        Livewire::test(CreateTour::class)
            ->assertFormFieldExists('audience.roles', fn (Field $field): bool => $field instanceof TagsInput);
    });
});
