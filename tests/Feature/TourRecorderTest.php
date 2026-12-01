<?php

use Arzcode\InfinitoOnboarding\Enums\TargetType;
use Arzcode\InfinitoOnboarding\Livewire\TourRecorder;
use Arzcode\InfinitoOnboarding\Models\Tour;
use Arzcode\InfinitoOnboarding\Models\TourStep;
use Arzcode\InfinitoOnboarding\Tests\Fixtures\User;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Livewire\Livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->author = User::factory()->create(['roles' => ['tour-author']]);
    $this->viewer = User::factory()->create();
});

describe('render hook', function (): void {
    it('renders the recorder instead of the overlay for authorised users', function (): void {
        $tour = Tour::factory()->create(['key' => 'orders']);
        TourStep::factory()->for($tour)->create();

        $this->actingAs($this->author)
            ->get('/admin?onboarding-record=orders')
            ->assertOk()
            ->assertSee('data-tour-recorder', escape: false)
            ->assertSee('infinitoOnboardingRecorder(', escape: false)
            ->assertSee('recorder.js', escape: false)
            ->assertDontSee('data-tour-overlay', escape: false);
    });

    it('never activates for unauthorised users', function (): void {
        Tour::factory()->create(['key' => 'orders']);

        $this->actingAs($this->viewer)
            ->get('/admin?onboarding-record=orders')
            ->assertOk()
            ->assertDontSee('data-tour-recorder', escape: false)
            ->assertDontSee('recorder.js', escape: false)
            ->assertSee('data-tour-overlay', escape: false);
    });

    it('creates an unpublished draft scoped to the current path when the key is new', function (): void {
        $this->actingAs($this->author)
            ->get('/admin?onboarding-record=brand-new-tour')
            ->assertOk()
            ->assertSee('data-tour-key="brand-new-tour"', escape: false);

        $tour = Tour::query()->where('key', 'brand-new-tour')->first();

        expect($tour)->not->toBeNull()
            ->and($tour->name)->toBe('Brand New Tour')
            ->and($tour->route_pattern)->toBe('admin')
            ->and($tour->published_at)->toBeNull();
    });

    it('rejects keys with unsafe characters', function (): void {
        $request = Request::create('/admin', 'GET', ['onboarding-record' => 'nope!']);

        expect(TourRecorder::resolveTourForRequest($request))->toBeNull()
            ->and(Tour::count())->toBe(0);
    });

    it('builds an exit url without the record flag', function (): void {
        $request = Request::create('/admin/orders?onboarding-record=x&page=2', 'GET');

        expect(TourRecorder::exitUrl($request))->toBe('http://localhost/admin/orders?page=2');
    });
});

describe('Livewire component', function (): void {
    it('refuses to mount for unauthorised users', function (): void {
        $tour = Tour::factory()->create();
        $this->actingAs($this->viewer);

        Livewire::test(TourRecorder::class, ['tourId' => $tour->id])->assertForbidden();
    });

    it('keeps the exit url captured on mount across Livewire requests', function (): void {
        $tour = Tour::factory()->create();
        $this->actingAs($this->author);

        $component = Livewire::test(TourRecorder::class, ['tourId' => $tour->id]);
        $exitUrl = $component->get('exitUrl');

        expect($exitUrl)->toBeString();

        $component->call('saveSteps', [['title' => 'x', 'target_type' => 'none']])
            ->assertSet('exitUrl', $exitUrl);
    });

    it('refuses to save for unauthorised users even with a mounted component', function (): void {
        $tour = Tour::factory()->create();
        $this->actingAs($this->author);
        $component = Livewire::test(TourRecorder::class, ['tourId' => $tour->id]);

        $this->actingAs($this->viewer);

        $component->call('saveSteps', [['title' => 'x', 'target_type' => 'none']])->assertForbidden();

        expect($tour->steps()->count())->toBe(0);
    });

    it('saves captured steps in order and returns their payloads', function (): void {
        $tour = Tour::factory()->create();
        $this->actingAs($this->author);

        $component = Livewire::test(TourRecorder::class, ['tourId' => $tour->id])
            ->call('saveSteps', [
                ['title' => 'Export', 'body' => '<p>Click</p>', 'placement' => 'bottom', 'target_type' => 'data_tour', 'target' => 'export-btn', 'extra' => ['strategy' => 'data-tour', 'score' => 'green']],
                ['title' => 'Filters', 'body' => '', 'placement' => 'auto', 'target_type' => 'css', 'target' => '#filters'],
                ['title' => 'Done', 'target_type' => 'none', 'target' => 'ignored'],
            ]);

        $steps = $tour->steps()->get();

        expect($steps)->toHaveCount(3)
            ->and($steps->pluck('title')->all())->toBe(['Export', 'Filters', 'Done'])
            ->and($steps->pluck('order')->all())->toBe([1, 2, 3])
            ->and($steps[0]->target_type)->toBe(TargetType::DataTour)
            ->and($steps[0]->extra)->toBe(['strategy' => 'data-tour', 'score' => 'green'])
            ->and($steps[2]->target)->toBeNull();

        $payload = $component->instance()->saveSteps([
            ['id' => $steps[0]->id, 'title' => 'Export', 'target_type' => 'data_tour', 'target' => 'export-btn'],
        ]);

        expect($payload)->toHaveCount(1)
            ->and($payload[0]['selector'])->toBe('[data-tour="export-btn"]')
            ->and($payload[0]['score'])->toBe('green');
    });

    it('keeps existing step ids, reorders and deletes removed steps', function (): void {
        $tour = Tour::factory()->create();
        $a = TourStep::factory()->for($tour)->order(1)->create(['title' => 'A']);
        $b = TourStep::factory()->for($tour)->order(2)->create(['title' => 'B']);
        $c = TourStep::factory()->for($tour)->order(3)->create(['title' => 'C']);
        $this->actingAs($this->author);

        Livewire::test(TourRecorder::class, ['tourId' => $tour->id])
            ->call('saveSteps', [
                ['id' => $c->id, 'title' => 'C', 'target_type' => 'data_tour', 'target' => 'c'],
                ['id' => $a->id, 'title' => 'A renamed', 'target_type' => 'data_tour', 'target' => 'a'],
            ]);

        expect($tour->steps()->pluck('title')->all())->toBe(['C', 'A renamed'])
            ->and($tour->steps()->pluck('id')->all())->toBe([$c->id, $a->id])
            ->and(TourStep::query()->whereKey($b->id)->exists())->toBeFalse();
    });

    it('validates the step payload', function (): void {
        $tour = Tour::factory()->create();
        $this->actingAs($this->author);

        Livewire::test(TourRecorder::class, ['tourId' => $tour->id])
            ->call('saveSteps', [['title' => '', 'target_type' => 'css', 'target' => '#x']])
            ->assertHasErrors(['steps.0.title']);

        Livewire::test(TourRecorder::class, ['tourId' => $tour->id])
            ->call('saveSteps', [['title' => 'x', 'target_type' => 'css', 'target' => null]])
            ->assertHasErrors(['steps.0.target']);

        expect($tour->steps()->count())->toBe(0);
    });

    it('loads and saves the default locale, whatever the current one', function (): void {
        config()->set('infinito-onboarding.locales', ['en', 'es']);
        app()->setLocale('es');
        $translations = ['es' => ['title' => 'Exportar', 'body' => '<p>Cuerpo</p>']];
        $tour = Tour::factory()->create();
        TourStep::factory()->for($tour)->untargeted()->create(['title' => 'Export', 'body' => '<p>Body</p>', 'translations' => $translations]);
        $this->actingAs($this->author);

        $component = Livewire::test(TourRecorder::class, ['tourId' => $tour->id]);
        $loaded = $component->viewData('steps');

        expect($loaded[0])->toMatchArray(['title' => 'Export', 'body' => '<p>Body</p>']);

        $saved = $component->instance()->saveSteps($loaded);

        expect($saved[0])->toMatchArray(['title' => 'Export', 'body' => '<p>Body</p>'])
            ->and($tour->steps()->sole())
            ->title->toBe('Export')
            ->body->toBe('<p>Body</p>')
            ->translations->toBe($translations);
    });

    it('keeps an empty default body empty when only its translation is filled', function (): void {
        config()->set('infinito-onboarding.locales', ['en', 'es']);
        app()->setLocale('es');
        $tour = Tour::factory()->create();
        TourStep::factory()->for($tour)->untargeted()->create(['body' => null, 'translations' => ['es' => ['body' => '<p>Cuerpo</p>']]]);
        $this->actingAs($this->author);

        expect(Livewire::test(TourRecorder::class, ['tourId' => $tour->id])->viewData('steps')[0]['body'])->toBeNull();
    });

    describe('with a recorder locale', function (): void {
        beforeEach(function (): void {
            config()->set('infinito-onboarding.locales', ['en', 'es']);
            $this->tour = Tour::factory()->create();
            $this->plugin = Filament::getPanel('admin')->getPlugin('infinito-onboarding');
            $this->plugin->recorderLocale(fn (): string => 'es');
            $this->actingAs($this->author);
        });

        afterEach(fn () => $this->plugin->recorderLocale(null));

        it('loads and saves that locale, whatever the current one', function (): void {
            TourStep::factory()->for($this->tour)->untargeted()->create(['title' => 'Export', 'body' => '<p>Body</p>', 'translations' => ['es' => ['title' => 'Exportar', 'body' => '<p>Cuerpo</p>']]]);

            $component = Livewire::test(TourRecorder::class, ['tourId' => $this->tour->id]);
            $steps = $component->viewData('steps');

            expect($steps[0])->toMatchArray(['title' => 'Exportar', 'body' => '<p>Cuerpo</p>']);

            $saved = $component->instance()->saveSteps([[...$steps[0], 'title' => 'Descargar']]);

            expect($saved[0]['title'])->toBe('Descargar')
                ->and($this->tour->steps()->sole())
                ->title->toBe('Export')
                ->body->toBe('<p>Body</p>')
                ->translations->toBe(['es' => ['title' => 'Descargar', 'body' => '<p>Cuerpo</p>']]);
        });

        it('does not save the default text shown for a missing translation', function (): void {
            TourStep::factory()->for($this->tour)->untargeted()->create(['title' => 'Export', 'body' => '<p>Body</p>']);

            $component = Livewire::test(TourRecorder::class, ['tourId' => $this->tour->id]);
            $steps = $component->viewData('steps');
            $component->instance()->saveSteps([[...$steps[0], 'title' => 'Exportar']]);

            expect($steps[0]['title'])->toBe('Export')
                ->and($this->tour->steps()->sole())
                ->title->toBe('Export')
                ->translations->toBe(['es' => ['title' => 'Exportar']]);
        });

        it('also fills the default locale of a new step', function (): void {
            Livewire::test(TourRecorder::class, ['tourId' => $this->tour->id])
                ->call('saveSteps', [['title' => 'Exportar', 'body' => '<p>Cuerpo</p>', 'target_type' => 'none']])
                ->assertHasNoErrors();

            expect($this->tour->steps()->sole())
                ->title->toBe('Exportar')
                ->body->toBe('<p>Cuerpo</p>')
                ->translations->toBe(['es' => ['title' => 'Exportar', 'body' => '<p>Cuerpo</p>']]);
        });

        it('keeps saving the locale it was opened in', function (): void {
            $step = TourStep::factory()->for($this->tour)->untargeted()->create(['title' => 'Export']);
            $component = Livewire::test(TourRecorder::class, ['tourId' => $this->tour->id]);

            $this->plugin->recorderLocale(fn (): string => 'en');
            $component->call('saveSteps', [['id' => $step->id, 'title' => 'Exportar', 'target_type' => 'none']]);

            expect($step->refresh())
                ->title->toBe('Export')
                ->translated('title', 'es')->toBe('Exportar');
        });

        it('shows its labels in that locale and leaves the page in its own', function (): void {
            $labels = Livewire::test(TourRecorder::class, ['tourId' => $this->tour->id])->viewData('labels');

            expect($labels['save'])->toBe(__('infinito-onboarding::onboarding.recorder.save', locale: 'es'))
                ->not->toBe(__('infinito-onboarding::onboarding.recorder.save'))
                ->and(app('translator')->getLocale())->toBe('en');
        });

        it('uses the default locale when that one is not configured', function (): void {
            $this->plugin->recorderLocale(fn (): string => 'de');
            $step = TourStep::factory()->for($this->tour)->untargeted()->create(['title' => 'Export']);

            Livewire::test(TourRecorder::class, ['tourId' => $this->tour->id])
                ->call('saveSteps', [['id' => $step->id, 'title' => 'Download', 'target_type' => 'none']]);

            expect($step->refresh())
                ->title->toBe('Download')
                ->translations->toBeNull();
        });
    });

    it('renders the existing steps and labels into the Alpine payload', function (): void {
        $tour = Tour::factory()->create(['key' => 'orders']);
        TourStep::factory()->for($tour)->create(['title' => 'Existing step']);
        $this->actingAs($this->author);

        Livewire::test(TourRecorder::class, ['tourId' => $tour->id])
            ->assertSee('Existing step')
            ->assertSeeHtml('data-tour-key="orders"')
            ->assertSee('Pick element');
    });
});
