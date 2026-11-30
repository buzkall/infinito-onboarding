<?php

namespace Arzcode\InfinitoOnboarding\Livewire;

use Arzcode\InfinitoOnboarding\Enums\TourEventType;
use Arzcode\InfinitoOnboarding\InfinitoOnboardingPlugin;
use Arzcode\InfinitoOnboarding\Models\Tour;
use Arzcode\InfinitoOnboarding\Models\TourCompletion;
use Arzcode\InfinitoOnboarding\Models\TourEvent;
use Arzcode\InfinitoOnboarding\Models\TourStep;
use Arzcode\InfinitoOnboarding\Support\Cast;
use Arzcode\InfinitoOnboarding\Support\TourAnalytics;
use Arzcode\InfinitoOnboarding\Support\TourResolver;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Renders the tour payload for the Alpine `infinitoOnboardingTour` component
 * and persists the seen-state when the user completes or dismisses it.
 */
class TourOverlay extends Component
{
    /** The tour to show. Null resolves it on mount from the current request. */
    #[Locked]
    public ?int $tourId = null;

    /** Preview mode: forced by an authorised user, never persists seen-state. */
    #[Locked]
    public bool $preview = false;

    /** The page path captured on first render (later Livewire requests hit /livewire/update). */
    #[Locked]
    public ?string $path = null;

    #[Locked]
    public ?string $tenantId = null;

    /** The render hook already resolved the tour (null: none due), so mount does not query again. */
    #[Locked]
    public bool $resolved = false;

    /** Times the tour was replayed on this page: part of the runner's wire:key, so each replay restarts it. */
    #[Locked]
    public int $runs = 0;

    public function mount(): void
    {
        $this->path ??= request()->path();
        $this->tenantId ??= static::currentTenantId();

        if ($this->tourId === null && ! $this->resolved) {
            $plugin = static::plugin();
            $this->preview = $plugin instanceof InfinitoOnboardingPlugin && static::isPreviewRequest($plugin, request());
            $this->tourId = static::resolveTour($this->user(), $this->path, $this->tenantId, $this->preview, static::previewKey(request()))?->id;
        }
    }

    /**
     * Replay this page's guided tour, whether or not the user has seen it.
     * Triggered from the browser: `$dispatch('infinito-onboarding:replay')`
     * in Alpine, or `Livewire.dispatch('infinito-onboarding:replay')`.
     */
    #[On('infinito-onboarding:replay')]
    public function replay(): void
    {
        $tour = static::replayableTourFor($this->user(), $this->path ?? '', $this->tenantId);

        if (! $tour instanceof Tour) {
            return;
        }

        $this->tourId = $tour->id;
        $this->preview = false;
        $this->runs++;
    }

    public function getTour(): ?Tour
    {
        if ($this->tourId === null) {
            return null;
        }

        return Tour::query()->with('steps')->find($this->tourId);
    }

    public function markCompleted(): void
    {
        $this->persist(completed: true);
        $this->record(TourEventType::Completed);
    }

    public function markDismissed(): void
    {
        $this->persist(completed: false);
        $this->record(TourEventType::Dismissed);
    }

    /**
     * Hint mode: the user dismissed one beacon. When every hint of the tour
     * has been dismissed the tour counts as completed.
     */
    public function dismissHint(int $stepId): void
    {
        $tour = $this->getTour();
        $user = $this->user();

        if (! $tour instanceof Tour || ! $user instanceof Authenticatable || $this->preview || ! $tour->isHint()) {
            return;
        }

        if ($tour->steps->doesntContain('id', $stepId)) {
            return;
        }

        $attributes = [
            'tour_id' => $tour->id,
            'user_id' => TourCompletion::userIdOf($user),
            'tenant_id' => TourCompletion::normalizeTenantId($this->tenantId),
            'seen_version' => $tour->version,
        ];

        try {
            /** @var TourCompletion $completion */
            $completion = TourCompletion::query()->firstOrCreate($attributes);
        } catch (UniqueConstraintViolationException) {
            /** @var TourCompletion $completion */
            $completion = TourCompletion::query()->where($attributes)->firstOrFail();
        }

        if (in_array($stepId, $completion->getDismissedStepIds(), true)) {
            return;
        }

        $dismissed = array_values(array_unique([...$completion->getDismissedStepIds(), $stepId]));
        $remaining = $tour->steps->map(fn (TourStep $step): int => $step->id)->diff($dismissed);

        $completion->meta = [...($completion->meta ?? []), 'dismissed_steps' => $dismissed];

        if ($remaining->isEmpty()) {
            $completion->completed_at ??= now()->toImmutable();
        }

        $completion->save();

        $this->record(TourEventType::Step, ['step_id' => $stepId, 'hint_dismissed' => true]);

        if ($remaining->isEmpty()) {
            $this->record(TourEventType::Completed);
        }
    }

    /**
     * Analytics reported by the browser: `view`, `step` (with step_id /
     * index) and `target_missing` (with selector). Completed / dismissed are
     * recorded server-side by the mark* actions.
     *
     * @param  array<string, mixed>  $meta
     */
    public function track(string $event, array $meta = []): void
    {
        if (! in_array($event, TourEventType::reportable(), true)) {
            return;
        }

        $this->record(TourEventType::from($event), $meta);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    protected function record(TourEventType $type, array $meta = []): void
    {
        if (! TourAnalytics::isEnabled() || $this->preview) {
            return;
        }

        $tour = $this->getTour();
        $user = $this->user();

        if (! $tour instanceof Tour || ! $user instanceof Authenticatable) {
            return;
        }

        if (static::exceedsEventRateLimit($user, $tour)) {
            return;
        }

        $stepId = isset($meta['step_id']) && is_numeric($meta['step_id']) ? (int) $meta['step_id'] : null;

        if ($stepId !== null && $tour->steps->doesntContain('id', $stepId)) {
            $stepId = null;
        }

        $meta = collect($meta)
            ->only(['index', 'selector', 'step_title', 'target_type', 'target', 'hint_dismissed'])
            ->map(fn (mixed $value): mixed => is_scalar($value) ? (is_string($value) ? mb_substr($value, 0, 500) : $value) : null)
            ->filter(fn (mixed $value): bool => $value !== null)
            ->all();

        TourEvent::query()->create([
            'tour_id' => $tour->id,
            'step_id' => $stepId,
            'user_id' => TourCompletion::userIdOf($user),
            'tenant_id' => TourCompletion::normalizeTenantId($this->tenantId),
            'version' => $tour->version,
            'event' => $type,
            'meta' => $meta === [] ? null : $meta,
            'created_at' => now(),
        ]);
    }

    /**
     * Events are reported from the browser, so cap how many one user can
     * store per tour to keep the events table from being flooded.
     */
    protected static function exceedsEventRateLimit(Authenticatable $user, Tour $tour): bool
    {
        $max = config('infinito-onboarding.analytics.max_events_per_minute', 60);

        if (! is_numeric($max) || (int) $max <= 0) {
            return false;
        }

        $key = 'infinito-onboarding:events:' . TourCompletion::userIdOf($user) . ':' . $tour->id;

        if (RateLimiter::tooManyAttempts($key, (int) $max)) {
            return true;
        }

        RateLimiter::hit($key, 60);

        return false;
    }

    protected function persist(bool $completed): void
    {
        $tour = $this->getTour();
        $user = $this->user();

        if (! $tour instanceof Tour || ! $user instanceof Authenticatable || $this->preview) {
            return;
        }

        $attributes = [
            'tour_id' => $tour->id,
            'user_id' => TourCompletion::userIdOf($user),
            'tenant_id' => TourCompletion::normalizeTenantId($this->tenantId),
            'seen_version' => $tour->version,
        ];

        $values = $completed
            ? ['completed_at' => now()]
            : ['dismissed_at' => now()];

        try {
            TourCompletion::query()->updateOrCreate($attributes, $values);
        } catch (UniqueConstraintViolationException) {
            // A concurrent request already stored the seen-state; nothing to do.
        }
    }

    public function render(): View
    {
        $tour = $this->getTour();

        /** @var view-string $view */
        $view = 'infinito-onboarding::livewire.tour-overlay';

        $payload = $tour instanceof Tour ? static::payloadFor($tour) : null;

        if ($tour?->isHint() && $payload !== null && ($user = $this->user()) instanceof Authenticatable) {
            $payload['dismissed_steps'] = $tour->completionFor(TourCompletion::userIdOf($user), $this->tenantId)?->getDismissedStepIds() ?? [];
        }

        return view($view, [
            'tour' => $tour,
            'payload' => $payload,
            'labels' => static::labels(),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers shared with the render hook
    |--------------------------------------------------------------------------
    */

    public static function resolveTourForRequest(InfinitoOnboardingPlugin $plugin, Request $request): ?Tour
    {
        $user = Filament::auth()->user();

        if ($user === null) {
            return null;
        }

        $tenantId = static::currentTenantId();
        $preview = static::isPreviewRequest($plugin, $request);
        $previewKey = static::previewKey($request);

        $tour = static::rememberForRequest(
            ['due', $user->getAuthIdentifier(), $request->path(), $tenantId, $preview, $previewKey],
            fn (): ?Tour => $preview
                ? static::resolveTour($user, $request->path(), $tenantId, $preview, $previewKey)
                : app(TourResolver::class)
                    ->withoutSeen(static::eligibleForRequest($user, $request->path(), $tenantId), $user, $tenantId)
                    ->first(),
        );

        return $tour instanceof Tour ? $tour : null;
    }

    public static function resolveTour(
        ?Authenticatable $user,
        string $path,
        ?string $tenantId,
        bool $preview = false,
        ?string $previewKey = null,
    ): ?Tour {
        if (! $user instanceof Authenticatable) {
            return null;
        }

        /** @var TourResolver $resolver */
        $resolver = app(TourResolver::class);

        if ($preview) {
            return $resolver->resolveForPreview($user, $path, $tenantId, $previewKey);
        }

        return $resolver->resolveFor($user, $path, $tenantId);
    }

    public static function isPreviewRequest(InfinitoOnboardingPlugin $plugin, Request $request): bool
    {
        $parameter = static::previewParameter();

        if (! $request->filled($parameter)) {
            return false;
        }

        return $plugin->isAuthorized();
    }

    public static function previewKey(Request $request): ?string
    {
        $value = $request->query(static::previewParameter());

        if (! is_string($value) || $value === '' || in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true)) {
            return null;
        }

        return $value;
    }

    public static function previewParameter(): string
    {
        return config()->string('infinito-onboarding.query_parameters.preview', 'onboarding-preview');
    }

    /**
     * The guided tour the current user can replay on the current page, for
     * host apps that show a "repeat the tour" entry only when there is one.
     * Call it while rendering the page, not from a Livewire update request.
     */
    public static function replayableTour(): ?Tour
    {
        $user = Filament::auth()->user();

        if (! $user instanceof Authenticatable) {
            return null;
        }

        return app(TourResolver::class)->replayableAmong(
            static::eligibleForRequest($user, request()->path(), static::currentTenantId()),
        );
    }

    /**
     * The page's eligible tours, loaded and gated once: both the tour that is
     * due and the one that can be replayed are picked from them.
     *
     * @return Collection<int, Tour>
     */
    protected static function eligibleForRequest(Authenticatable $user, string $path, ?string $tenantId): Collection
    {
        $tours = static::rememberForRequest(
            ['eligible', $user->getAuthIdentifier(), $path, $tenantId],
            fn (): Collection => app(TourResolver::class)->eligibleFor($user, $path, $tenantId),
        );

        return $tours instanceof Collection ? $tours->whereInstanceOf(Tour::class) : new Collection;
    }

    /**
     * Keep a lookup for the rest of the request: the render hook and the host
     * app's own components (a "repeat the tour" button) ask the same question
     * while one page renders. Stored on the request, so nothing outlives it.
     *
     * @param  list<mixed>  $key
     * @param  Closure(): mixed  $resolve
     */
    protected static function rememberForRequest(array $key, Closure $resolve): mixed
    {
        $attributes = request()->attributes;
        $name = 'infinito-onboarding.' . md5(serialize($key));

        if (! $attributes->has($name)) {
            $attributes->set($name, $resolve());
        }

        return $attributes->get($name);
    }

    public static function replayableTourFor(?Authenticatable $user, string $path, ?string $tenantId): ?Tour
    {
        if (! $user instanceof Authenticatable) {
            return null;
        }

        /** @var TourResolver $resolver */
        $resolver = app(TourResolver::class);

        return $resolver->replayableFor($user, $path, $tenantId);
    }

    public static function currentTenantId(): ?string
    {
        $plugin = static::plugin();

        if ($plugin instanceof InfinitoOnboardingPlugin) {
            return $plugin->getTenantId();
        }

        return Cast::string(Filament::getTenant()?->getKey());
    }

    /**
     * The tenant authors manage tours for: the current tenant, or null when
     * the plugin keeps authoring central (->tenant(…, scopeAuthoring: false)).
     */
    public static function authoringTenantId(): ?string
    {
        if (static::plugin()?->scopesAuthoringToTenant() === false) {
            return null;
        }

        return static::currentTenantId();
    }

    /**
     * @return array<string, mixed>
     */
    public static function payloadFor(Tour $tour): array
    {
        return [
            'tour' => [
                'id' => $tour->id,
                'key' => $tour->key,
                'name' => $tour->translated('name'),
                'mode' => $tour->mode->value,
                'version' => $tour->version,
            ],
            'steps' => $tour->steps
                ->map(fn (TourStep $step): array => [...$step->toPayload(), 'body' => $step->renderedBody()])
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            'next' => __('infinito-onboarding::onboarding.overlay.next'),
            'previous' => __('infinito-onboarding::onboarding.overlay.previous'),
            'done' => __('infinito-onboarding::onboarding.overlay.done'),
            'close' => __('infinito-onboarding::onboarding.overlay.close'),
            'progress' => __('infinito-onboarding::onboarding.overlay.progress', ['current' => '{{current}}', 'total' => '{{total}}']),
            'got_it' => __('infinito-onboarding::onboarding.hints.got_it'),
            'dismiss_all' => __('infinito-onboarding::onboarding.hints.dismiss_all'),
            'open_hint' => __('infinito-onboarding::onboarding.hints.open'),
        ];
    }

    protected function user(): ?Authenticatable
    {
        return Filament::auth()->user();
    }

    protected static function plugin(): ?InfinitoOnboardingPlugin
    {
        $panel = Filament::getCurrentPanel();

        if ($panel === null || ! $panel->hasPlugin('infinito-onboarding')) {
            return null;
        }

        /** @var InfinitoOnboardingPlugin $plugin */
        $plugin = $panel->getPlugin('infinito-onboarding');

        return $plugin;
    }
}
