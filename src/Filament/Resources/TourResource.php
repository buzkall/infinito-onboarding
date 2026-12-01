<?php

namespace Arzcode\InfinitoOnboarding\Filament\Resources;

use Arzcode\InfinitoOnboarding\Enums\TourMode;
use Arzcode\InfinitoOnboarding\Filament\Resources\TourResource\Pages\CreateTour;
use Arzcode\InfinitoOnboarding\Filament\Resources\TourResource\Pages\EditTour;
use Arzcode\InfinitoOnboarding\Filament\Resources\TourResource\Pages\ListTours;
use Arzcode\InfinitoOnboarding\Filament\Resources\TourResource\RelationManagers\StepsRelationManager;
use Arzcode\InfinitoOnboarding\Filament\Support\TranslationTabs;
use Arzcode\InfinitoOnboarding\InfinitoOnboardingPlugin;
use Arzcode\InfinitoOnboarding\Livewire\TourOverlay;
use Arzcode\InfinitoOnboarding\Models\Tour;
use Arzcode\InfinitoOnboarding\Support\Cast;
use Arzcode\InfinitoOnboarding\Support\Locales;
use Arzcode\InfinitoOnboarding\Support\PanelRoutes;
use Arzcode\InfinitoOnboarding\Support\Segments;
use Arzcode\InfinitoOnboarding\Support\TenantTargets;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Livewire\Component;
use UnitEnum;

class TourResource extends Resource
{
    protected static ?string $model = Tour::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMap;

    protected static ?string $slug = 'onboarding-tours';

    protected static ?string $recordTitleAttribute = 'name';

    // tours are authoring config, not records people look up: keep them out of the panel's global search
    protected static bool $isGloballySearchable = false;

    protected static bool $hasTitleCaseModelLabel = false;

    /**
     * Tours are scoped by their `tenant_id` column (see getEloquentQuery())
     * rather than Filament's ownership relationship, which Tour does not have.
     */
    protected static bool $isScopedToTenant = false;

    public static function getModelLabel(): string
    {
        return __('infinito-onboarding::onboarding.resource.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('infinito-onboarding::onboarding.resource.plural_label');
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return static::plugin()?->getNavigationGroup() ?? parent::getNavigationGroup();
    }

    public static function getNavigationSort(): ?int
    {
        return static::plugin()?->getNavigationSort() ?? parent::getNavigationSort();
    }

    /**
     * Access is gated by the plugin's authorize() closure only; a policy is not
     * required, but if the app registers one for Tour it is honoured too.
     */
    public static function canAccess(): bool
    {
        $plugin = static::plugin();

        if (! $plugin instanceof InfinitoOnboardingPlugin || ! $plugin->isAuthorized()) {
            return false;
        }

        return parent::canAccess();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                Section::make(__('infinito-onboarding::onboarding.resource.sections.basics'))
                    ->columnSpan(2)
                    ->columns(2)
                    ->schema([
                        ...(Locales::isMultilingual() ? [] : [static::nameField()]),
                        TextInput::make('key')
                            ->label(__('infinito-onboarding::onboarding.resource.fields.key'))
                            ->helperText(__('infinito-onboarding::onboarding.resource.fields.key_help'))
                            ->required()
                            ->alphaDash()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true),
                        ...(Locales::isMultilingual() ? [] : [static::descriptionField()]),
                        Select::make('mode')
                            ->label(__('infinito-onboarding::onboarding.resource.fields.mode'))
                            ->options(TourMode::class)
                            ->default(TourMode::Tour)
                            ->required()
                            ->native(false),
                        TextInput::make('version')
                            ->label(__('infinito-onboarding::onboarding.resource.fields.version'))
                            ->helperText(__('infinito-onboarding::onboarding.resource.fields.version_help'))
                            ->default('1')
                            ->required()
                            ->maxLength(50),
                        TextInput::make('route_pattern')
                            ->label(__('infinito-onboarding::onboarding.resource.fields.route_pattern'))
                            ->helperText(__('infinito-onboarding::onboarding.resource.fields.route_pattern_help'))
                            ->placeholder('admin/orders*')
                            ->datalist(fn (): array => PanelRoutes::patterns())
                            ->maxLength(255)
                            ->columnSpanFull(),
                    ]),

                Section::make(__('infinito-onboarding::onboarding.resource.sections.publishing'))
                    ->columnSpan(1)
                    ->schema([
                        Toggle::make('is_active')
                            ->label(__('infinito-onboarding::onboarding.resource.fields.is_active'))
                            ->default(true),
                        Toggle::make('is_published')
                            ->label(__('infinito-onboarding::onboarding.resource.fields.is_published'))
                            ->live()
                            ->afterStateHydrated(function (Toggle $component, Get $get): void {
                                $component->state(filled($get('published_at')));
                            })
                            ->afterStateUpdated(function (Set $set, Get $get, bool $state): void {
                                if ($state && blank($get('published_at'))) {
                                    $set('published_at', now()->toDateTimeString());
                                }
                            }),
                        DateTimePicker::make('published_at')
                            ->label(__('infinito-onboarding::onboarding.resource.fields.published_at'))
                            ->seconds(false)
                            ->visible(fn (Get $get): bool => (bool) $get('is_published')),
                        DateTimePicker::make('starts_at')
                            ->label(__('infinito-onboarding::onboarding.resource.fields.starts_at'))
                            ->seconds(false),
                        DateTimePicker::make('ends_at')
                            ->label(__('infinito-onboarding::onboarding.resource.fields.ends_at'))
                            ->seconds(false)
                            ->after('starts_at'),
                        TextInput::make('sort')
                            ->label(__('infinito-onboarding::onboarding.resource.fields.sort'))
                            ->numeric()
                            ->default(0)
                            ->minValue(0),
                    ]),

                ...TranslationTabs::make(
                    fields: [
                        'name' => fn (string $path, string $locale): TextInput => TextInput::make($path)
                            ->label(__('infinito-onboarding::onboarding.resource.fields.name'))
                            ->maxLength(255),
                        'description' => fn (string $path, string $locale): Textarea => Textarea::make($path)
                            ->label(__('infinito-onboarding::onboarding.resource.fields.description'))
                            ->rows(2),
                    ],
                    default: [static::nameField(), static::descriptionField()]
                ),

                Section::make(__('infinito-onboarding::onboarding.resource.sections.audience'))
                    ->description(__('infinito-onboarding::onboarding.resource.sections.audience_help'))
                    ->columnSpanFull()
                    ->columns(4)
                    ->schema([
                        static::roleField('audience.roles')
                            ->label(__('infinito-onboarding::onboarding.resource.fields.audience_roles')),
                        static::roleField('audience.exclude_roles')
                            ->label(__('infinito-onboarding::onboarding.resource.fields.audience_exclude_roles'))
                            ->helperText(__('infinito-onboarding::onboarding.resource.fields.audience_exclude_roles_help')),
                        TagsInput::make('audience.permissions')
                            ->label(__('infinito-onboarding::onboarding.resource.fields.audience_permissions'))
                            ->placeholder('export orders'),
                        Select::make('audience.segments')
                            ->label(__('infinito-onboarding::onboarding.resource.fields.audience_segments'))
                            ->helperText(__('infinito-onboarding::onboarding.resource.fields.audience_segments_help'))
                            ->multiple()
                            ->options(fn (): array => app(Segments::class)->options())
                            ->visible(fn (): bool => app(Segments::class)->names() !== []),
                        Select::make('audience.tenants')
                            ->label(__('infinito-onboarding::onboarding.resource.fields.audience_tenants'))
                            ->helperText(__('infinito-onboarding::onboarding.resource.fields.audience_tenants_help'))
                            ->multiple()
                            ->searchable()
                            ->options(fn (): array => app(TenantTargets::class)->options())
                            ->visible(fn (): bool => app(TenantTargets::class)->hasOptions()),
                        Select::make('audience.tenant_groups')
                            ->label(__('infinito-onboarding::onboarding.resource.fields.audience_tenant_groups'))
                            ->helperText(__('infinito-onboarding::onboarding.resource.fields.audience_tenant_groups_help'))
                            ->multiple()
                            ->options(fn (): array => app(TenantTargets::class)->groupOptions())
                            ->visible(fn (): bool => app(TenantTargets::class)->hasGroups()),
                        TextInput::make('tenant_id')
                            ->label(__('infinito-onboarding::onboarding.resource.fields.tenant_id'))
                            ->helperText(__('infinito-onboarding::onboarding.resource.fields.tenant_id_help'))
                            ->visible(fn (): bool => (bool) Filament::getCurrentPanel()?->hasTenancy() && TourOverlay::currentTenantId() === null),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort')
            ->reorderable('sort')
            ->columns([
                TextColumn::make('name')
                    ->label(__('infinito-onboarding::onboarding.resource.fields.name'))
                    ->searchable()
                    ->sortable()
                    ->description(fn (Tour $record): ?string => $record->route_pattern),
                TextColumn::make('key')
                    ->label(__('infinito-onboarding::onboarding.resource.fields.key'))
                    ->badge()
                    ->color('gray')
                    ->copyable()
                    ->searchable(),
                TextColumn::make('mode')
                    ->label(__('infinito-onboarding::onboarding.resource.fields.mode'))
                    ->badge(),
                TextColumn::make('version')
                    ->label(__('infinito-onboarding::onboarding.resource.fields.version'))
                    ->sortable(),
                IconColumn::make('published_at')
                    ->label(__('infinito-onboarding::onboarding.resource.fields.is_published'))
                    ->boolean()
                    ->getStateUsing(fn (Tour $record): bool => $record->isPublished())
                    ->tooltip(fn (Tour $record): ?string => $record->published_at?->toDayDateTimeString()),
                TextColumn::make('steps_count')
                    ->label(__('infinito-onboarding::onboarding.resource.fields.steps_count'))
                    ->counts('steps')
                    ->alignCenter(),
                TextColumn::make('completions_count')
                    ->label(__('infinito-onboarding::onboarding.resource.fields.completions_count'))
                    ->counts('completions')
                    ->alignCenter(),
                ToggleColumn::make('is_active')
                    ->label(__('infinito-onboarding::onboarding.resource.fields.is_active')),
            ])
            ->filters([
                SelectFilter::make('mode')->options(TourMode::class),
                TernaryFilter::make('is_active'),
            ])
            ->recordActions([
                static::previewAction(),
                static::recordStepsAction(),
                EditAction::make(),
                static::resetSeenStateAction(),
                DeleteAction::make(),
            ])
            ->toolbarActions(static::bulkActions());
    }

    /**
     * Shared with the steps table.
     *
     * @return list<BulkActionGroup>
     */
    public static function bulkActions(): array
    {
        if (! config()->boolean('infinito-onboarding.bulk_actions', true)) {
            return [];
        }

        return [
            BulkActionGroup::make([
                DeleteBulkAction::make(),
            ]),
        ];
    }

    public static function previewAction(): Action
    {
        return Action::make('preview')
            ->label(__('infinito-onboarding::onboarding.resource.actions.preview'))
            ->icon(Heroicon::OutlinedPlay)
            ->color('gray')
            ->url(fn (Tour $record): string => $record->getPreviewUrl())
            ->openUrlInNewTab();
    }

    /**
     * Opens record mode on the tour's page. When the route pattern does not
     * name a single page, a modal asks for the URL to record on.
     */
    public static function recordStepsAction(): Action
    {
        return Action::make('recordSteps')
            ->label(__('infinito-onboarding::onboarding.resource.actions.record_steps'))
            ->icon(Heroicon::OutlinedCursorArrowRays)
            ->color('gray')
            ->url(function (?Tour $record, Component $livewire): ?string {
                $tour = static::actionTour($record, $livewire);

                return $tour->hasSinglePageRoute() ? $tour->getRecordUrl() : null;
            })
            ->modalHeading(__('infinito-onboarding::onboarding.resource.actions.record_steps'))
            ->modalDescription(__('infinito-onboarding::onboarding.resource.actions.record_steps_description'))
            ->modalSubmitActionLabel(__('infinito-onboarding::onboarding.resource.actions.record_submit'))
            ->fillForm(fn (?Tour $record, Component $livewire): array => ['path' => static::actionTour($record, $livewire)->getPagePath()])
            ->schema([
                static::pagePathInput(),
            ])
            ->action(function (array $data, ?Tour $record, Component $livewire, Action $action): void {
                $action->redirect(static::actionTour($record, $livewire)->getRecordUrl(Tour::normalisePagePath(Cast::string($data['path'] ?? null) ?? '')));
            });
    }

    /**
     * Creates an unpublished draft tour for the given page and opens record
     * mode on it.
     */
    public static function recordNewTourAction(): Action
    {
        return Action::make('recordNewTour')
            ->label(__('infinito-onboarding::onboarding.resource.actions.record_new_tour'))
            ->icon(Heroicon::OutlinedCursorArrowRays)
            ->color('gray')
            ->modalDescription(__('infinito-onboarding::onboarding.resource.actions.record_new_tour_description'))
            ->modalSubmitActionLabel(__('infinito-onboarding::onboarding.resource.actions.record_submit'))
            ->schema([
                TextInput::make('name')
                    ->label(__('infinito-onboarding::onboarding.resource.fields.name'))
                    ->required()
                    ->maxLength(255)
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (Set $set, Get $get, ?string $state): void {
                        if (blank($get('key')) && filled($state)) {
                            $set('key', Str::slug($state));
                        }
                    }),
                TextInput::make('key')
                    ->label(__('infinito-onboarding::onboarding.resource.fields.key'))
                    ->helperText(__('infinito-onboarding::onboarding.resource.fields.key_help'))
                    ->required()
                    ->alphaDash()
                    ->maxLength(255)
                    ->unique(Tour::class, 'key'),
                static::pagePathInput(),
            ])
            ->action(function (array $data, Action $action): void {
                $path = (string) Tour::normalisePagePath(Cast::string($data['path'] ?? null) ?? '');

                $tour = Tour::query()->create(static::mutateFormData([
                    'name' => $data['name'],
                    'key' => $data['key'],
                    'route_pattern' => Str::before($path, '?'),
                    'is_active' => true,
                    'is_published' => false,
                ]));

                $action->redirect($tour->getRecordUrl($path));
            });
    }

    protected static function pagePathInput(): TextInput
    {
        return TextInput::make('path')
            ->label(__('infinito-onboarding::onboarding.resource.fields.record_path'))
            ->helperText(__('infinito-onboarding::onboarding.resource.fields.record_path_help'))
            ->prefix(rtrim(url('/'), '/') . '/')
            ->placeholder('admin/orders')
            ->required()
            ->maxLength(2048)
            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || Tour::normalisePagePath($value) === null) {
                    $fail(__('infinito-onboarding::onboarding.resource.fields.record_path_invalid'));
                }
            });
    }

    /**
     * The tour a record action acts on: the row or page record, or the owner
     * of the steps relation manager for its header action.
     */
    protected static function actionTour(?Tour $record, Component $livewire): Tour
    {
        if ($record instanceof Tour || ! $livewire instanceof RelationManager) {
            return $record ?? throw new \LogicException('The record steps action needs a tour.');
        }

        /** @var Tour $tour */
        $tour = $livewire->getOwnerRecord();

        return $tour;
    }

    public static function resetSeenStateAction(): Action
    {
        return Action::make('resetSeenState')
            ->label(__('infinito-onboarding::onboarding.resource.actions.reset_seen_state'))
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('warning')
            ->requiresConfirmation()
            ->modalDescription(__('infinito-onboarding::onboarding.resource.actions.reset_seen_state_confirm'))
            ->action(function (Tour $record): void {
                $deleted = $record->completions()->toBase()->delete();

                Notification::make()
                    ->title(__('infinito-onboarding::onboarding.resource.actions.reset_seen_state_done', ['count' => $deleted]))
                    ->success()
                    ->send();
            });
    }

    public static function getRelations(): array
    {
        return [
            StepsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTours::route('/'),
            'create' => CreateTour::route('/create'),
            'edit' => EditTour::route('/{record}/edit'),
        ];
    }

    /**
     * @return Builder<Tour>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<Tour> $query */
        $query = parent::getEloquentQuery();

        return $query
            ->manageableIn(TourOverlay::authoringTenantId())
            ->withCount(['steps', 'completions']);
    }

    /**
     * Applied by the create and edit pages before saving: turns the virtual
     * `is_published` toggle into `published_at` and drops empty audience
     * criteria so the JSON column stays null when nothing is restricted.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function mutateFormData(array $data): array
    {
        $isPublished = (bool) ($data['is_published'] ?? filled($data['published_at'] ?? null));
        unset($data['is_published']);

        if (! $isPublished) {
            $data['published_at'] = null;
        } elseif (blank($data['published_at'] ?? null)) {
            $data['published_at'] = now();
        }

        $audience = collect((array) ($data['audience'] ?? []))
            ->map(fn (mixed $value): mixed => is_array($value) ? array_values(array_filter($value, filled(...))) : $value)
            ->filter(fn (mixed $value): bool => filled($value))
            ->all();

        $data['audience'] = $audience === [] ? null : $audience;

        if (($tenantId = TourOverlay::authoringTenantId()) !== null) {
            $data['tenant_id'] = $tenantId;
        }

        if (array_key_exists('translations', $data)) {
            $data['translations'] = Tour::cleanTranslations(is_array($data['translations']) ? $data['translations'] : null);
        }

        return $data;
    }

    protected static function nameField(): TextInput
    {
        return TextInput::make('name')
            ->label(__('infinito-onboarding::onboarding.resource.fields.name'))
            ->required()
            ->maxLength(255)
            ->live(onBlur: true)
            ->afterStateUpdated(function (Set $set, Get $get, ?string $state): void {
                if (blank($get('key')) && filled($state)) {
                    $set('key', Str::slug($state));
                }
            });
    }

    protected static function descriptionField(): Textarea
    {
        return Textarea::make('description')
            ->label(__('infinito-onboarding::onboarding.resource.fields.description'))
            ->rows(2)
            ->columnSpanFull();
    }

    /**
     * A select of the configured role enum's cases, or free text with
     * suggestions from spatie/laravel-permission when there is no enum.
     */
    protected static function roleField(string $name): Select|TagsInput
    {
        $options = static::roleEnumOptions();

        if ($options !== []) {
            return Select::make($name)
                ->multiple()
                ->options($options);
        }

        return TagsInput::make($name)
            ->suggestions(fn (): array => static::roleSuggestions())
            ->placeholder('admin');
    }

    /**
     * @return array<string, string>
     */
    public static function roleEnumOptions(): array
    {
        $enum = Cast::string(config('infinito-onboarding.role_enum'));

        if ($enum === null || ! enum_exists($enum) || ! is_subclass_of($enum, BackedEnum::class)) {
            return [];
        }

        $options = [];

        foreach ($enum::cases() as $case) {
            $label = $case instanceof HasLabel ? $case->getLabel() : null;
            $options[(string) $case->value] = $label instanceof Htmlable ? $label->toHtml() : ($label ?? $case->name);
        }

        return $options;
    }

    /**
     * @return array<int, string>
     */
    protected static function roleSuggestions(): array
    {
        $roleModel = config('permission.models.role');

        if (! is_string($roleModel) || ! is_a($roleModel, Model::class, true)) {
            return [];
        }

        try {
            return $roleModel::query()->toBase()->pluck('name')->map(fn (mixed $name): string => Cast::string($name) ?? '')->filter()->unique()->values()->all();
        } catch (\Throwable) {
            return [];
        }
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
