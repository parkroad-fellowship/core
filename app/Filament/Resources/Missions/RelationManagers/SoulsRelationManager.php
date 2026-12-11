<?php

namespace App\Filament\Resources\Missions\RelationManagers;

use App\Enums\PRFActiveStatus;
use App\Enums\PRFSoulDecisionType;
use App\Jobs\Soul\UpdateJob;
use App\Jobs\SoulTally\RecordJob;
use App\Models\ClassGroup;
use App\Models\Mission;
use App\Models\Soul;
use App\Models\SoulTally;
use App\Services\Souls\SoulTotals;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Colors\Color;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class SoulsRelationManager extends RelationManager
{
    protected static string $relationship = 'souls';

    protected static ?string $navigationIcon = 'heroicon-o-heart';

    protected static ?string $title = 'Souls';

    protected static ?string $label = 'Soul';

    protected static ?string $pluralLabel = 'Souls';

    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        $count = self::totalFor($ownerRecord);

        return $count > 0 ? (string) $count : null;
    }

    public static function getBadgeColor(Model $ownerRecord, string $pageClass): ?string
    {
        return self::totalFor($ownerRecord) > 0 ? 'success' : 'gray';
    }

    private static function totalFor(Model $ownerRecord): int
    {
        return $ownerRecord instanceof Mission ? SoulTotals::forMission($ownerRecord)->total : 0;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Student Information')
                ->description('Basic information about the student')
                ->schema([
                    Grid::make(2)
                        ->columnSpanFull()
                        ->schema([
                            TextInput::make('full_name')
                                ->label('Full Name')
                                ->helperText('Complete name of the student')
                                ->required()
                                ->maxLength(255)
                                ->placeholder('Enter full name'),

                            TextInput::make('admission_number')
                                ->label('Admission Number')
                                ->helperText('Student admission or registration number')
                                ->maxLength(255)
                                ->placeholder('Enter admission number'),
                        ]),
                    Grid::make(2)
                        ->columnSpanFull()
                        ->schema([
                            Select::make('class_group_id')
                                ->label('Class Group')
                                ->helperText('Select the class group this student belongs to')
                                ->relationship(
                                    name: 'classGroup',
                                    titleAttribute: 'name',
                                    modifyQueryUsing: fn($query) => $query->where('is_active', PRFActiveStatus::ACTIVE),
                                )
                                ->searchable()
                                ->preload()
                                ->required(),
                            Select::make('decision_type')
                                ->label('Decision Type')
                                ->helperText('Select the decision type for this student')
                                ->options(PRFSoulDecisionType::getOptions())
                                ->default(PRFSoulDecisionType::SALVATION)
                                ->required(),
                        ]),
                    Textarea::make('notes')->label('Notes')->helperText('Any additional notes about the student'),
                ])
                ->columnSpanFull(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('full_name')
            ->description(fn(): ?string => $this->summaryLine())
            ->columns([
                TextColumn::make('full_name')
                    ->label('Name')
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->tooltip('Student full name'),

                TextColumn::make('admission_number')
                    ->label('Admission')
                    ->searchable()
                    ->sortable()
                    ->badge()
                    ->color(Color::Blue)
                    ->placeholder('N/A')
                    ->tooltip('Student admission number'),

                TextColumn::make('classGroup.name')
                    ->label('Class')
                    ->searchable()
                    ->sortable()
                    ->badge()
                    ->color(Color::Green)
                    ->placeholder('Not assigned')
                    ->tooltip('Class group'),

                TextColumn::make('decision_type')
                    ->label('Decision')
                    ->formatStateUsing(fn($record) => $record->decision_type?->getLabel())
                    ->badge()
                    ->color(fn($record) => $record->decision_type?->getColor())
                    ->sortable()
                    ->icon(fn($record) => $record->decision_type?->getIcon())
                    ->tooltip(fn($record) => $record->notes),

                IconColumn::make('has_notes')
                    ->label('Notes')
                    ->getStateUsing(fn($record) => !empty($record->notes))
                    ->boolean()
                    ->trueIcon('heroicon-o-document-text')
                    ->falseIcon('heroicon-o-minus')
                    ->trueColor(Color::Green)
                    ->falseColor(Color::Gray)
                    ->tooltip(fn($record) => $record->notes ?? 'No notes'),

                TextColumn::make('created_at')
                    ->label('Added')
                    ->dateTime('M j, Y')
                    ->timezone(Auth::user()->timezone)
                    ->sortable()
                    ->since()
                    ->tooltip('Date when student was added'),
            ])
            ->filters([
                SelectFilter::make('decision_type')
                    ->label('Decision Type')
                    ->options(PRFSoulDecisionType::getOptions())
                    ->multiple(),

                SelectFilter::make('class_group_id')
                    ->label('Class Group')
                    ->relationship('classGroup', 'name')
                    ->searchable()
                    ->preload(),

                TernaryFilter::make('has_admission_number')
                    ->label('Has Admission')
                    ->placeholder('All students')
                    ->trueLabel('With admission number')
                    ->falseLabel('Without admission number')
                    ->queries(
                        true: fn($query) => $query->whereNotNull('admission_number'),
                        false: fn($query) => $query->whereNull('admission_number'),
                    ),

                TernaryFilter::make('has_notes')
                    ->label('Has Notes')
                    ->placeholder('All students')
                    ->trueLabel('With notes')
                    ->falseLabel('Without notes')
                    ->queries(
                        true: fn($query) => $query->whereNotNull('notes')->where('notes', '!=', ''),
                        false: fn($query) => $query->where(fn($q) => $q->whereNull('notes')->orWhere('notes', '')),
                    ),

                Filter::make('created_at')
                    ->label('Date Added')
                    ->schema([
                        DatePicker::make('created_from')->native(false)->label('From'),
                        DatePicker::make('created_until')->native(false)->label('Until'),
                    ])
                    ->query(function ($query, array $data) {
                        return $query->when($data['created_from'], fn($query, $date) => $query->whereDate(
                            'created_at',
                            '>=',
                            $date,
                        ))->when($data['created_until'], fn($query, $date) => $query->whereDate(
                            'created_at',
                            '<=',
                            $date,
                        ));
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['created_from'] ?? null) {
                            $indicators[] = 'From: ' . Carbon::parse($data['created_from'])->toFormattedDateString();
                        }
                        if ($data['created_until'] ?? null) {
                            $indicators[] = 'Until: ' . Carbon::parse($data['created_until'])->toFormattedDateString();
                        }

                        return $indicators;
                    }),
            ])
            ->filtersFormColumns(2)
            ->headerActions([
                $this->recordTotalsAction(),
                CreateAction::make()
                    ->icon('heroicon-o-plus-circle')
                    ->color(Color::Green)
                    ->label('Add Soul')
                    ->after(function ($record) {
                        Notification::make()
                            ->title('Soul added! ')
                            ->body('New student has been added to the mission souls.')
                            ->success()
                            ->send();
                    }),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make()->color(Color::Gray),

                    EditAction::make()
                        ->color(Color::Orange)
                        ->after(function ($record) {
                            Notification::make()->title('Student updated')->success()->send();
                        }),

                    DeleteAction::make()->color(Color::Red),
                ])
                    ->label('Actions')
                    ->icon('heroicon-m-ellipsis-vertical')
                    ->size('sm')
                    ->color('gray')
                    ->button(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('assign_class_group')
                        ->label('Assign Class')
                        ->icon('heroicon-o-academic-cap')
                        ->color(Color::Blue)
                        ->form([
                            Select::make('class_group_id')
                                ->label('Class Group')
                                ->relationship(
                                    name: 'classGroup',
                                    titleAttribute: 'name',
                                    modifyQueryUsing: fn($query) => $query->where('is_active', PRFActiveStatus::ACTIVE),
                                )
                                ->searchable()
                                ->preload()
                                ->required(),
                        ])
                        ->action(function ($records, array $data) {
                            $classGroupULID = ClassGroup::query()->whereKey($data['class_group_id'])->value('ulid');
                            $records->each(function (Soul $record) use ($classGroupULID) {
                                UpdateJob::dispatchSync([
                                    'mission_ulid' => $record->mission?->ulid,
                                    'class_group_ulid' => $classGroupULID,
                                    'full_name' => $record->full_name,
                                    'admission_number' => $record->admission_number,
                                    'decision_type' => $record->decision_type,
                                    'notes' => $record->notes,
                                ], $record->ulid);
                            });

                            Notification::make()
                                ->title('Class group assigned')
                                ->body('Class group has been assigned to ' . count($records) . ' students.')
                                ->success()
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),

                    BulkAction::make('change_decision_type')
                        ->label('Change Decision Type')
                        ->icon('heroicon-o-heart')
                        ->color(Color::Purple)
                        ->form([
                            Select::make('decision_type')
                                ->label('Decision Type')
                                ->options(PRFSoulDecisionType::getOptions())
                                ->required(),
                        ])
                        ->action(function ($records, array $data) {
                            $records->each(function (Soul $record) use ($data) {
                                UpdateJob::dispatchSync([
                                    'mission_ulid' => $record->mission?->ulid,
                                    'class_group_ulid' => $record->classGroup?->ulid,
                                    'full_name' => $record->full_name,
                                    'admission_number' => $record->admission_number,
                                    'decision_type' => $data['decision_type'],
                                    'notes' => $record->notes,
                                ], $record->ulid);
                            });

                            Notification::make()
                                ->title('Decision type updated')
                                ->body('Decision type has been updated for ' . count($records) . ' students.')
                                ->success()
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),

                    DeleteBulkAction::make()->color(Color::Red),
                ]),
            ])
            ->defaultSort('created_at', 'desc')
            ->striped()
            ->modifyQueryUsing(fn($query) => $query->with(['classGroup']));
    }

    private function recordTotalsAction(): Action
    {
        $fields = array_map(fn(PRFSoulDecisionType $type): TextInput => TextInput::make("counts.{$type->value}")
            ->label($type->getLabel())
            ->helperText('Total for this mission, including the people already named.')
            ->numeric()
            ->integer()
            ->minValue(0)
            ->maxValue(2147483647), PRFSoulDecisionType::cases());

        return Action::make('record_totals')
            ->label('Record totals')
            ->icon('heroicon-o-calculator')
            ->color(Color::Blue)
            // Saving creates, changes and (for a cleared field) deletes tallies.
            ->visible(
                fn(): bool => (
                    !$this->isReadOnly()
                    && userCan(SoulTally::permission('create'))
                    && userCan(SoulTally::permission('edit'))
                    && userCan(SoulTally::permission('delete'))
                ),
            )
            ->schema($fields)
            ->fillForm(fn(): array => [
                'counts' => $this
                    ->mission()
                    ->soulTallies()
                    ->get()
                    ->mapWithKeys(fn(SoulTally $tally): array => [$tally->decision_type->value => $tally->count])
                    ->all(),
            ])
            ->action(function (array $data): void {
                /** @var array{counts: array<int, int|string|null>} $data */
                RecordJob::dispatchSync($this->mission(), array_map(fn(int|string|null $count): ?int => blank($count)
                    ? null
                    : (int) $count, $data['counts']));

                Notification::make()->title('Totals saved')->success()->send();
            });
    }

    /**
     * For example "Salvation 120 (15 named) · Total 120", or nothing when no souls are recorded.
     */
    private function summaryLine(): ?string
    {
        $summary = SoulTotals::forMission($this->mission());

        if ($summary->total === 0) {
            return null;
        }

        $parts = array_map(
            fn(array $decision): string => "{$decision['label']} {$decision['total']} ({$decision['named']} named)",
            $summary->toArray()['by_decision'],
        );

        return implode(' · ', [...$parts, "Total {$summary->total}"]);
    }

    private function mission(): Mission
    {
        $mission = $this->getOwnerRecord();
        assert($mission instanceof Mission);

        return $mission;
    }

    protected function canCreate(): bool
    {
        return userCan(Soul::permission('create'));
    }
}
