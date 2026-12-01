<?php

namespace Arzcode\InfinitoOnboarding;

use Arzcode\InfinitoOnboarding\Filament\Resources\TourResource;
use Arzcode\InfinitoOnboarding\Livewire\ChangelogTrigger;
use Arzcode\InfinitoOnboarding\Livewire\TourOverlay;
use Arzcode\InfinitoOnboarding\Livewire\TourRecorder;
use Arzcode\InfinitoOnboarding\Models\Tour;
use Arzcode\InfinitoOnboarding\Support\Cast;
use Arzcode\InfinitoOnboarding\Support\Locales;
use Arzcode\InfinitoOnboarding\Support\Segments;
use Arzcode\InfinitoOnboarding\Support\TenantTargets;
use Closure;
use Filament\Contracts\Plugin;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Support\Concerns\EvaluatesClosures;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Blade;
use UnitEnum;

class InfinitoOnboardingPlugin implements Plugin
{
    use EvaluatesClosures;

    protected bool|Closure $isEnabled = true;

    protected ?Closure $authorizeUsing = null;

    protected bool|Closure $hasResource = false;

    /** @var class-string<TourResource> */
    protected string $resourceClass = TourResource::class;

    protected string|UnitEnum|null $navigationGroup = null;

    protected ?int $navigationSort = null;

    protected bool|Closure $hasTopbarTrigger = false;

    protected string $topbarTriggerHook = PanelsRenderHook::GLOBAL_SEARCH_AFTER;

    protected ?Closure $pageUrlUsing = null;

    protected ?Closure $recorderLocaleUsing = null;

    protected ?Closure $tenantUsing = null;

    protected bool $scopesAuthoringToTenant = true;

    /** @var (Closure(): iterable<array-key, mixed>)|null */
    protected ?Closure $tenantOptions = null;

    /** @var (Closure(): iterable<array-key, mixed>)|null */
    protected ?Closure $tenantGroups = null;

    public static function make(): static
    {
        /** @var static $plugin */
        $plugin = app(static::class);

        return $plugin;
    }

    public static function get(): static
    {
        /** @var static $plugin */
        $plugin = filament(static::make()->getId());

        return $plugin;
    }

    public function getId(): string
    {
        return 'infinito-onboarding';
    }

    /** @var array<string, array<string, mixed>|Closure> */
    protected array $segments = [];

    public function register(Panel $panel): void
    {
        if ($this->hasResource()) {
            $panel->resources([$this->resourceClass]);
        }

        /** @var Segments $registry */
        $registry = app(Segments::class);

        foreach ($this->segments as $name => $definition) {
            $registry->register($name, $definition);
        }

        /** @var TenantTargets $targets */
        $targets = app(TenantTargets::class);

        if ($this->tenantOptions instanceof Closure) {
            $targets->setOptions($this->tenantOptions);
        }

        if ($this->tenantGroups instanceof Closure) {
            $targets->setGroups($this->tenantGroups);
        }
    }

    /**
     * Define a reusable audience segment tours can target through
     * `audience.segments`: either criteria (`['roles' => [...]]`) or a closure
     * receiving the user.
     *
     * @param  array<string, mixed>|Closure  $definition
     */
    public function segment(string $name, array|Closure $definition): static
    {
        $this->segments[$name] = $definition;

        return $this;
    }

    /**
     * @param  array<string, array<string, mixed>|Closure>  $segments
     */
    public function segments(array $segments): static
    {
        foreach ($segments as $name => $definition) {
            $this->segment((string) $name, $definition);
        }

        return $this;
    }

    public function boot(Panel $panel): void
    {
        $this->registerOverlayHook($panel);
        $this->registerTopbarTriggerHook($panel);
    }

    /*
    |--------------------------------------------------------------------------
    | Options
    |--------------------------------------------------------------------------
    */

    /**
     * Switch the whole overlay on or off (e.g. `->enabled(fn () => ! app()->runningUnitTests())`).
     */
    public function enabled(bool|Closure $condition = true): static
    {
        $this->isEnabled = $condition;

        return $this;
    }

    public function isEnabled(): bool
    {
        return (bool) $this->evaluate($this->isEnabled);
    }

    /**
     * Who may manage tours: preview them regardless of seen-state, use record
     * mode and access the TourResource. Receives the authenticated user.
     *
     * Defaults to nobody, so management features are opt-in.
     */
    public function authorize(Closure $callback): static
    {
        $this->authorizeUsing = $callback;

        return $this;
    }

    /**
     * Register the TourResource in the panel so tours can be managed from the
     * UI. Off by default; call it before passing the plugin to the panel:
     * `InfinitoOnboardingPlugin::make()->resource()`.
     *
     * @param  class-string<TourResource>|null  $resource  A subclass to customise the resource.
     */
    public function resource(bool|Closure $condition = true, ?string $resource = null): static
    {
        $this->hasResource = $condition;

        if ($resource !== null) {
            $this->resourceClass = $resource;
        }

        return $this;
    }

    public function hasResource(): bool
    {
        return (bool) $this->evaluate($this->hasResource);
    }

    /**
     * @return class-string<TourResource>
     */
    public function getResourceClass(): string
    {
        return $this->resourceClass;
    }

    public function navigationGroup(string|UnitEnum|null $group): static
    {
        $this->navigationGroup = $group;

        return $this;
    }

    public function getNavigationGroup(): string|UnitEnum|null
    {
        return $this->navigationGroup;
    }

    public function navigationSort(?int $sort): static
    {
        $this->navigationSort = $sort;

        return $this;
    }

    public function getNavigationSort(): ?int
    {
        return $this->navigationSort;
    }

    /**
     * Show a "What's new" button in the topbar with a dot badge while an
     * unseen changelog exists. Users can re-open the latest changelogs from
     * it at any time.
     *
     * @param  string  $hook  The panel render hook to render the button into.
     */
    public function topbarTrigger(bool|Closure $condition = true, string $hook = PanelsRenderHook::GLOBAL_SEARCH_AFTER): static
    {
        $this->hasTopbarTrigger = $condition;
        $this->topbarTriggerHook = $hook;

        return $this;
    }

    public function hasTopbarTrigger(): bool
    {
        return (bool) $this->evaluate($this->hasTopbarTrigger);
    }

    /**
     * Build the URL the Preview and Record actions open for a page path, when
     * the page is on another host than the panel tours are managed in, e.g. a
     * tenant subdomain: `->pageUrl(fn (string $path) => "https://acme.app.test/{$path}")`.
     * The closure receives `$path` and `$tour`; return null for the default URL.
     * The user must also pass the authorize() closure of the panel it opens.
     */
    public function pageUrl(?Closure $callback): static
    {
        $this->pageUrlUsing = $callback;

        return $this;
    }

    public function getPageUrl(string $path, Tour $tour): string
    {
        $url = $this->pageUrlUsing instanceof Closure
            ? Cast::string($this->evaluate($this->pageUrlUsing, ['path' => $path, 'tour' => $tour]))
            : null;

        return filled($url) ? $url : url($path);
    }

    /**
     * The locale record mode shows its interface and edits the steps in, e.g.
     * the author's: `->recorderLocale(fn (User $user) => $user->locale)`. The
     * closure receives the authenticated user. Without it, or when it returns
     * a locale missing from the `locales` config, record mode edits the
     * default locale and its interface follows the page.
     */
    public function recorderLocale(?Closure $callback): static
    {
        $this->recorderLocaleUsing = $callback;

        return $this;
    }

    public function getRecorderLocale(): ?string
    {
        if (! $this->recorderLocaleUsing instanceof Closure) {
            return null;
        }

        $locale = Cast::string($this->evaluate($this->recorderLocaleUsing, [
            'user' => Filament::auth()->user(),
        ]));

        return in_array($locale, Locales::all(), true) ? $locale : null;
    }

    /**
     * Resolve the tenant id from somewhere other than Filament tenancy, e.g.
     * a database-per-tenant app: `->tenant(fn () => Tenant::current()?->id)`.
     * It scopes tours, seen-state and analytics exactly as a Filament tenant
     * would. Without it, the panel's Filament tenant is used.
     */
    public function tenant(?Closure $callback, bool $scopeAuthoring = true): static
    {
        $this->tenantUsing = $callback;
        $this->scopesAuthoringToTenant = $scopeAuthoring;

        return $this;
    }

    /**
     * Whether authors working inside a tenant only manage that tenant's tours
     * (the resource, record-mode drafts). Pass `scopeAuthoring: false` to
     * ->tenant() when tours are authored centrally and targeted at tenants
     * through ->tenantOptions() / ->tenantGroups() instead.
     */
    public function scopesAuthoringToTenant(): bool
    {
        return $this->scopesAuthoringToTenant;
    }

    /**
     * Tenants a tour can be targeted at, one by one, in the resource's
     * audience section: `fn () => Team::pluck('name', 'id')`.
     *
     * @param  Closure(): iterable<array-key, mixed>  $options  tenant id => label
     */
    public function tenantOptions(Closure $options): static
    {
        $this->tenantOptions = $options;

        return $this;
    }

    /**
     * Groups of tenants a tour can be targeted at, e.g. by language or plan:
     * `fn () => ['es' => ['label' => 'Spanish', 'tenants' => [1, 4]]]`.
     * Membership is read when the tour resolves, so new tenants join their
     * groups without editing the tour.
     *
     * @param  Closure(): iterable<array-key, mixed>  $groups
     */
    public function tenantGroups(Closure $groups): static
    {
        $this->tenantGroups = $groups;

        return $this;
    }

    public function getTenantId(): ?string
    {
        if ($this->tenantUsing instanceof Closure) {
            $tenantId = Cast::string($this->evaluate($this->tenantUsing));

            // Compare explicitly: tenant `0` is falsy but still a real tenant.
            return $tenantId === '' ? null : $tenantId;
        }

        return Cast::string(Filament::getTenant()?->getKey());
    }

    public function isAuthorized(?Authenticatable $user = null): bool
    {
        $user ??= Filament::auth()->user();

        if ($user === null || ! $this->authorizeUsing instanceof Closure) {
            return false;
        }

        return (bool) $this->evaluate($this->authorizeUsing, [
            'user' => $user,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Overlay
    |--------------------------------------------------------------------------
    */

    protected function registerTopbarTriggerHook(Panel $panel): void
    {
        $panelId = $panel->getId();
        $flag = "infinito-onboarding.topbar-trigger-hook.{$panelId}";

        if (app()->bound($flag)) {
            return;
        }

        app()->instance($flag, true);

        FilamentView::registerRenderHook(
            $this->topbarTriggerHook,
            fn (): string => $this->renderTopbarTrigger($panelId),
        );
    }

    public function renderTopbarTrigger(string $panelId): string
    {
        if (Filament::getCurrentPanel()?->getId() !== $panelId) {
            return '';
        }

        if (! $this->isEnabled() || ! $this->hasTopbarTrigger()) {
            return '';
        }

        if (Filament::auth()->guest()) {
            return '';
        }

        return Blade::render('@livewire($component)', [
            'component' => ChangelogTrigger::class,
        ]);
    }

    protected function renderRecorder(): string
    {
        $tour = TourRecorder::resolveTourForRequest(request());

        if (! $tour instanceof Tour) {
            return '';
        }

        return Blade::render('@livewire($component, $params)', [
            'component' => TourRecorder::class,
            'params' => ['tourId' => $tour->id],
        ]);
    }

    protected function registerOverlayHook(Panel $panel): void
    {
        $panelId = $panel->getId();

        // Guard against booting the same panel twice within one request. Bound
        // to the container (not a static) so a fresh application, e.g. every
        // test case, registers again.
        $flag = "infinito-onboarding.overlay-hook.{$panelId}";

        if (app()->bound($flag)) {
            return;
        }

        app()->instance($flag, true);

        // Filament's render hook scopes are page classes, not panels, so the
        // closure guards on the current panel id: a plugin registered in two
        // panels never renders twice, and never leaks into a panel that did
        // not register it.
        FilamentView::registerRenderHook(
            PanelsRenderHook::BODY_END,
            fn (): string => $this->renderOverlay($panelId),
        );
    }

    public function renderOverlay(string $panelId): string
    {
        if (Filament::getCurrentPanel()?->getId() !== $panelId) {
            return '';
        }

        if (! $this->isEnabled()) {
            return '';
        }

        if (Filament::auth()->guest()) {
            return '';
        }

        if (TourRecorder::isRecordRequest($this, request())) {
            return $this->renderRecorder();
        }

        $tour = TourOverlay::resolveTourForRequest($this, request());

        // with nothing due, the overlay still renders (idle) when the page has a
        // tour the user can replay, so it is there to hear the replay event
        if (! $tour instanceof Tour && ! TourOverlay::replayableTour() instanceof Tour) {
            return '';
        }

        return Blade::render('@livewire($component, $params)', [
            'component' => TourOverlay::class,
            'params' => [
                'tourId' => $tour?->id,
                'resolved' => true,
                'preview' => TourOverlay::isPreviewRequest($this, request()),
            ],
        ]);
    }
}
