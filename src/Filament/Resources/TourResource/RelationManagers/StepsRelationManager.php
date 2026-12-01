<?php

namespace Arzcode\InfinitoOnboarding\Filament\Resources\TourResource\RelationManagers;

use Arzcode\InfinitoOnboarding\Enums\Placement;
use Arzcode\InfinitoOnboarding\Enums\TargetType;
use Arzcode\InfinitoOnboarding\Filament\Resources\TourResource;
use Arzcode\InfinitoOnboarding\Filament\Support\TranslationTabs;
use Arzcode\InfinitoOnboarding\Models\TourStep;
use Arzcode\InfinitoOnboarding\Support\Cast;
use Arzcode\InfinitoOnboarding\Support\Locales;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

class StepsRelationManager extends RelationManager
{
    protected static string $relationship = 'steps';

    protected static ?string $recordTitleAttribute = 'title';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('infinito-onboarding::onboarding.resource.steps.title');
    }

    protected static function getModelLabel(): ?string
    {
        return __('infinito-onboarding::onboarding.resource.steps.label');
    }

    protected static function getPluralModelLabel(): ?string
    {
        return __('infinito-onboarding::onboarding.resource.steps.title');
    }

    protected static function titleField(): TextInput
    {
        return TextInput::make('title')
            ->label(__('infinito-onboarding::onboarding.resource.steps.fields.title'))
            ->required()
            ->maxLength(255)
            ->columnSpanFull();
    }

    protected static function bodyField(): RichEditor
    {
        return RichEditor::make('body')
            ->label(__('infinito-onboarding::onboarding.resource.steps.fields.body'))
            ->toolbarButtons(['bold', 'italic', 'link', 'bulletList', 'orderedList', 'underline'])
            ->columnSpanFull();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                ...TranslationTabs::make(
                    fields: [
                        'title' => fn (string $path, string $locale): TextInput => TextInput::make($path)
                            ->label(__('infinito-onboarding::onboarding.resource.steps.fields.title'))
                            ->maxLength(255),
                        'body' => fn (string $path, string $locale): RichEditor => RichEditor::make($path)
                            ->label(__('infinito-onboarding::onboarding.resource.steps.fields.body'))
                            ->toolbarButtons(['bold', 'italic', 'link', 'bulletList', 'orderedList', 'underline']),
                    ],
                    default: [static::titleField(), static::bodyField()]
                ),
                ...(Locales::isMultilingual() ? [] : [static::titleField()]),
                Select::make('target_type')
                    ->label(__('infinito-onboarding::onboarding.resource.steps.fields.target_type'))
                    ->options(TargetType::class)
                    ->default(TargetType::DataTour)
                    ->required()
                    ->native(false)
                    ->live(),
                TextInput::make('target')
                    ->label(fn (Get $get): string => $get('target_type') === TargetType::Css->value || $get('target_type') === TargetType::Css
                        ? __('infinito-onboarding::onboarding.resource.steps.fields.target_css')
                        : __('infinito-onboarding::onboarding.resource.steps.fields.target_data_tour'))
                    ->helperText(fn (Get $get): string => $get('target_type') === TargetType::Css->value || $get('target_type') === TargetType::Css
                        ? __('infinito-onboarding::onboarding.resource.steps.fields.target_css_help')
                        : __('infinito-onboarding::onboarding.resource.steps.fields.target_data_tour_help'))
                    ->placeholder(fn (Get $get): string => $get('target_type') === TargetType::Css->value || $get('target_type') === TargetType::Css
                        ? '#orders-table thead'
                        : 'export-orders')
                    ->required(fn (Get $get): bool => $get('target_type') !== TargetType::None->value && $get('target_type') !== TargetType::None)
                    ->visible(fn (Get $get): bool => $get('target_type') !== TargetType::None->value && $get('target_type') !== TargetType::None)
                    ->maxLength(255),
                ...(Locales::isMultilingual() ? [] : [static::bodyField()]),
                Select::make('placement')
                    ->label(__('infinito-onboarding::onboarding.resource.steps.fields.placement'))
                    ->options(Placement::class)
                    ->default(Placement::Auto)
                    ->required()
                    ->native(false),
                Toggle::make('extra.advance_on_click')
                    ->label(__('infinito-onboarding::onboarding.resource.steps.fields.advance_on_click'))
                    ->helperText(__('infinito-onboarding::onboarding.resource.steps.fields.advance_on_click_help'))
                    ->default(false),
                Section::make(__('infinito-onboarding::onboarding.resource.steps.fields.before'))
                    ->description(__('infinito-onboarding::onboarding.resource.steps.fields.before_help'))
                    ->collapsible()
                    ->collapsed(fn (?TourStep $record): bool => ! $record instanceof TourStep || $record->getBeforeActions() === [])
                    ->columnSpanFull()
                    ->schema([
                        Repeater::make('extra.before')
                            ->hiddenLabel()
                            ->columns(3)
                            ->defaultItems(0)
                            ->addActionLabel(__('infinito-onboarding::onboarding.resource.steps.fields.before_add'))
                            ->schema([
                                Select::make('type')
                                    ->label(__('infinito-onboarding::onboarding.resource.steps.fields.before_type'))
                                    ->options([
                                        'click' => __('infinito-onboarding::onboarding.resource.steps.before_types.click'),
                                        'wait' => __('infinito-onboarding::onboarding.resource.steps.before_types.wait'),
                                    ])
                                    ->default('click')
                                    ->required()
                                    ->native(false),
                                TextInput::make('target')
                                    ->label(__('infinito-onboarding::onboarding.resource.steps.fields.before_target'))
                                    ->helperText(__('infinito-onboarding::onboarding.resource.steps.fields.before_target_help'))
                                    ->required()
                                    ->maxLength(255),
                                TextInput::make('timeout')
                                    ->label(__('infinito-onboarding::onboarding.resource.steps.fields.before_timeout'))
                                    ->numeric()
                                    ->default(2000)
                                    ->minValue(0)
                                    ->suffix('ms'),
                            ])
                            ->mutateDehydratedStateUsing(fn (?array $state): array => static::normaliseBeforeActions($state)),
                    ]),
            ]);
    }

    /**
     * @param  array<mixed>|null  $state
     * @return array<int, array{type: string, target_type: string, target: string, timeout: int}>
     */
    protected static function normaliseBeforeActions(?array $state): array
    {
        $actions = [];

        foreach ($state ?? [] as $action) {
            if (! is_array($action)) {
                continue;
            }

            $target = Cast::string($action['target'] ?? null) ?? '';
            $isSelector = (bool) preg_match('/[#.\[\]>:\s]/', $target);

            $actions[] = [
                'type' => Cast::string($action['type'] ?? null) ?? 'click',
                'target_type' => $isSelector ? TargetType::Css->value : TargetType::DataTour->value,
                'target' => $target,
                'timeout' => Cast::int($action['timeout'] ?? null) ?? 2000,
            ];
        }

        return $actions;
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    protected static function cleanStepData(array $data): array
    {
        if (array_key_exists('translations', $data)) {
            $data['translations'] = TourStep::cleanTranslations(is_array($data['translations']) ? $data['translations'] : null);
        }

        return $data;
    }

    /**
     * Keeps the `extra` values the form has no field for. The recorded score
     * and strategy describe the old target, so they go when it changes.
     *
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    protected static function keepHiddenExtra(array $data, TourStep $step): array
    {
        $extra = $step->extra ?? [];

        $edited = (clone $step)->fill([
            'target_type' => $data['target_type'] ?? $step->target_type,
            'target' => $data['target'] ?? $step->target,
        ]);

        if ($edited->isDirty(['target_type', 'target'])) {
            $extra = Arr::except($extra, ['score', 'strategy']);
        }

        $data['extra'] = [...$extra, ...(is_array($data['extra'] ?? null) ? $data['extra'] : [])];

        return $data;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('order')
            ->reorderable('order')
            ->columns([
                TextColumn::make('order')
                    ->label('#')
                    ->sortable(),
                TextColumn::make('title')
                    ->label(__('infinito-onboarding::onboarding.resource.steps.fields.title'))
                    ->searchable(),
                TextColumn::make('target_type')
                    ->label(__('infinito-onboarding::onboarding.resource.steps.fields.target_type'))
                    ->badge(),
                TextColumn::make('target')
                    ->label(__('infinito-onboarding::onboarding.resource.steps.fields.target'))
                    ->fontFamily('mono')
                    ->limit(40)
                    ->placeholder('—'),
                TextColumn::make('placement')
                    ->label(__('infinito-onboarding::onboarding.resource.steps.fields.placement'))
                    ->badge()
                    ->color('gray'),
            ])
            ->headerActions([
                TourResource::recordStepsAction(),
                CreateAction::make()
                    ->mutateDataUsing(function (array $data): array {
                        $data['order'] ??= (Cast::int($this->getRelationship()->max('order')) ?? 0) + 1;

                        return static::cleanStepData($data);
                    }),
            ])
            ->recordActions([
                EditAction::make()
                    ->mutateDataUsing(fn (array $data, TourStep $record): array => static::keepHiddenExtra(static::cleanStepData($data), $record)),
                DeleteAction::make(),
            ])
            ->toolbarActions(TourResource::bulkActions());
    }
}
