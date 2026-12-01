<?php

namespace Arzcode\InfinitoOnboarding\Livewire;

use Arzcode\InfinitoOnboarding\Enums\Placement;
use Arzcode\InfinitoOnboarding\Enums\TargetType;
use Arzcode\InfinitoOnboarding\InfinitoOnboardingPlugin;
use Arzcode\InfinitoOnboarding\InfinitoOnboardingServiceProvider;
use Arzcode\InfinitoOnboarding\Models\Tour;
use Arzcode\InfinitoOnboarding\Models\TourStep;
use Arzcode\InfinitoOnboarding\Support\Locales;
use Arzcode\InfinitoOnboarding\Support\OnboardingDatabase;
use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Record mode: the visual step author. Rendered instead of the overlay when
 * an authorised user visits a page with `?onboarding-record=<tour-key>`.
 */
class TourRecorder extends Component
{
    #[Locked]
    public int $tourId;

    /** Captured on mount: later Livewire requests hit /livewire/update. */
    #[Locked]
    public ?string $exitUrl = null;

    /**
     * The plugin's recorderLocale(). Captured on mount: the steps must be
     * saved in the locale they were loaded in.
     */
    #[Locked]
    public ?string $locale = null;

    public function mount(): void
    {
        $this->locale = $this->authorizeAccess()->getRecorderLocale();

        $this->exitUrl ??= static::exitUrl(request());
    }

    public function getTour(): Tour
    {
        return Tour::query()->with('steps')->manageableIn(TourOverlay::authoringTenantId())->findOrFail($this->tourId);
    }

    /**
     * Replace the tour's steps with the given list (in order). Existing steps
     * keep their ids when the payload references them; everything else is
     * recreated. Their text is saved in the recorder's locale.
     *
     * @param  array<int, array<string, mixed>>  $steps
     * @return array<int, array<string, mixed>> The saved steps as payloads
     */
    public function saveSteps(array $steps): array
    {
        $this->authorizeAccess();

        /** @var array<int, array{id?: int|string|null, title: string, body?: string|null, placement?: string|null, target_type: string, target?: string|null, extra?: array<string, mixed>|null}> $validated */
        $validated = Validator::make(['steps' => $steps], [
            'steps' => ['array'],
            'steps.*.id' => ['nullable', 'integer'],
            'steps.*.title' => ['required', 'string', 'max:255'],
            'steps.*.body' => ['nullable', 'string'],
            'steps.*.placement' => ['nullable', 'in:' . implode(',', array_column(Placement::cases(), 'value'))],
            'steps.*.target_type' => ['required', 'in:' . implode(',', array_column(TargetType::cases(), 'value'))],
            'steps.*.target' => ['nullable', 'string', 'max:255', 'required_unless:steps.*.target_type,' . TargetType::None->value],
            'steps.*.extra' => ['nullable', 'array'],
        ])->validate()['steps'] ?? [];

        $tour = $this->getTour();

        OnboardingDatabase::connection()->transaction(function () use ($tour, $validated): void {
            $keptIds = [];

            foreach (array_values($validated) as $order => $data) {
                $targetType = TargetType::from($data['target_type']);

                $attributes = [
                    'order' => $order + 1,
                    'placement' => Placement::tryFrom($data['placement'] ?? 'auto') ?? Placement::Auto,
                    'target_type' => $targetType,
                    'target' => $targetType === TargetType::None ? null : ($data['target'] ?? null),
                    'extra' => $data['extra'] ?? null,
                ];

                $step = null;

                if (! empty($data['id'])) {
                    $step = $tour->steps()->whereKey($data['id'])->first();
                }

                $step ??= $tour->steps()->make();
                $step->fill($attributes);
                $this->fillText($step, 'title', $data['title']);
                $this->fillText($step, 'body', $data['body'] ?? null);
                $step->save();

                $keptIds[] = $step->getKey();
            }

            $tour->steps()->whereKeyNot($keptIds)->delete();
        });

        return $this->getTour()->steps->map(fn (TourStep $step): array => $this->stepPayload($step))->values()->all();
    }

    public function render(): View
    {
        $tour = $this->getTour();

        /** @var view-string $view */
        $view = 'infinito-onboarding::livewire.tour-recorder';

        return view($view, [
            'tour' => $tour,
            'tourPayload' => TourOverlay::payloadFor($tour)['tour'],
            'steps' => $tour->steps->map(fn (TourStep $step): array => $this->stepPayload($step))->values()->all(),
            'labels' => $this->localisedLabels(),
            'exitUrl' => $this->exitUrl,
            'scriptSrc' => FilamentAsset::getScriptSrc('infinito-onboarding-recorder', InfinitoOnboardingServiceProvider::$assetPackage),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers shared with the render hook
    |--------------------------------------------------------------------------
    */

    public static function isRecordRequest(InfinitoOnboardingPlugin $plugin, Request $request): bool
    {
        if (! $request->filled(static::recordParameter())) {
            return false;
        }

        return $plugin->isAuthorized();
    }

    /**
     * The tour to record, created as an unpublished draft (scoped to the
     * current path) when the key is unknown so authors can start clicking
     * straight away.
     */
    public static function resolveTourForRequest(Request $request): ?Tour
    {
        $key = $request->query(static::recordParameter());

        if (! is_string($key) || ! preg_match('/^[A-Za-z0-9_\-.]+$/', $key)) {
            return null;
        }

        $tenantId = TourOverlay::authoringTenantId();

        $tour = Tour::query()->firstOrCreate(
            ['key' => $key],
            [
                'name' => Str::headline($key),
                'route_pattern' => trim($request->path(), '/'),
                'published_at' => null,
                'is_active' => true,
                'tenant_id' => $tenantId,
            ],
        );

        // Keys are unique across tenants: never hand another tenant's tour over.
        if ($tenantId !== null && $tour->tenant_id !== $tenantId) {
            return null;
        }

        return $tour;
    }

    public static function recordParameter(): string
    {
        return config()->string('infinito-onboarding.query_parameters.record', 'onboarding-record');
    }

    public static function exitUrl(Request $request): string
    {
        $query = $request->query();
        unset($query[static::recordParameter()]);

        return $request->url() . ($query !== [] ? '?' . http_build_query($query) : '');
    }

    /**
     * @return array<string, mixed>
     */
    public static function labels(): array
    {
        return [
            'title' => __('infinito-onboarding::onboarding.recorder.title'),
            'pick' => __('infinito-onboarding::onboarding.recorder.pick'),
            'picking' => __('infinito-onboarding::onboarding.recorder.picking'),
            'picking_hint' => __('infinito-onboarding::onboarding.recorder.picking_hint'),
            'centred' => __('infinito-onboarding::onboarding.recorder.centred'),
            'empty' => __('infinito-onboarding::onboarding.recorder.empty'),
            'preview' => __('infinito-onboarding::onboarding.recorder.preview'),
            'save' => __('infinito-onboarding::onboarding.recorder.save'),
            'saving' => __('infinito-onboarding::onboarding.recorder.saving'),
            'saved' => __('infinito-onboarding::onboarding.recorder.saved'),
            'save_failed' => __('infinito-onboarding::onboarding.recorder.save_failed'),
            'exit' => __('infinito-onboarding::onboarding.recorder.exit'),
            'minimise' => __('infinito-onboarding::onboarding.recorder.minimise'),
            'confirm_exit' => __('infinito-onboarding::onboarding.recorder.confirm_exit'),
            'step_title' => __('infinito-onboarding::onboarding.recorder.step_title'),
            'step_body' => __('infinito-onboarding::onboarding.recorder.step_body'),
            'step_placement' => __('infinito-onboarding::onboarding.recorder.step_placement'),
            'target' => __('infinito-onboarding::onboarding.recorder.target'),
            'no_target' => __('infinito-onboarding::onboarding.recorder.no_target'),
            'retarget' => __('infinito-onboarding::onboarding.recorder.retarget'),
            'add_step' => __('infinito-onboarding::onboarding.recorder.add_step'),
            'update_step' => __('infinito-onboarding::onboarding.recorder.update_step'),
            'cancel' => __('infinito-onboarding::onboarding.recorder.cancel'),
            'edit' => __('infinito-onboarding::onboarding.recorder.edit'),
            'remove' => __('infinito-onboarding::onboarding.recorder.remove'),
            'unsaved' => __('infinito-onboarding::onboarding.recorder.unsaved'),
            'before' => __('infinito-onboarding::onboarding.recorder.before'),
            'before_pick' => __('infinito-onboarding::onboarding.recorder.before_pick'),
            'before_help' => __('infinito-onboarding::onboarding.recorder.before_help'),
            'advance_on_click' => __('infinito-onboarding::onboarding.recorder.advance_on_click'),
            'placements' => collect(Placement::cases())->mapWithKeys(fn (Placement $placement): array => [$placement->value => $placement->getLabel()])->all(),
            'tour' => TourOverlay::labels(),
        ];
    }

    protected function contentLocale(): string
    {
        return $this->locale ?? Locales::default();
    }

    /**
     * Unchanged text is left alone: for a missing translation it is another
     * locale's. A new step also gets it in the default locale, whose title is
     * required.
     */
    protected function fillText(TourStep $step, string $attribute, ?string $value): void
    {
        if (! $step->exists) {
            $step->setTranslation(Locales::default(), $attribute, $value);
        } elseif ((string) $value === (string) $step->translated($attribute, $this->contentLocale())) {
            return;
        }

        $step->setTranslation($this->contentLocale(), $attribute, $value);
    }

    /**
     * Only switches the translator: app()->setLocale() would also change the
     * locale of the rest of the page, such as its dates.
     *
     * @return array<string, mixed>
     */
    protected function localisedLabels(): array
    {
        $translator = app('translator');
        $pageLocale = $translator->getLocale();

        try {
            $translator->setLocale($this->locale ?? $pageLocale);

            return static::labels();
        } finally {
            $translator->setLocale($pageLocale);
        }
    }

    /**
     * The text in the locale saveSteps() writes it back to, which may not be
     * the page's, as in the overlay's payload.
     *
     * @return array<string, mixed>
     */
    protected function stepPayload(TourStep $step): array
    {
        $extra = $step->extra ?? [];

        return [
            ...$step->toPayload(),
            'title' => $step->translated('title', $this->contentLocale()),
            'body' => $step->translated('body', $this->contentLocale()),
            'score' => $extra['score'] ?? ($step->target_type === TargetType::DataTour ? 'green' : ($step->target_type === TargetType::None ? null : 'amber')),
            'strategy' => $extra['strategy'] ?? null,
            'hint' => null,
        ];
    }

    protected function authorizeAccess(): InfinitoOnboardingPlugin
    {
        $panel = Filament::getCurrentPanel();

        if ($panel === null || ! $panel->hasPlugin('infinito-onboarding')) {
            throw new HttpException(403, 'Record mode is not available in this panel.');
        }

        /** @var InfinitoOnboardingPlugin $plugin */
        $plugin = $panel->getPlugin('infinito-onboarding');

        if (! $plugin->isAuthorized()) {
            throw new HttpException(403, 'You are not allowed to record tours.');
        }

        return $plugin;
    }
}
