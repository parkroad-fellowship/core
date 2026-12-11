<?php

namespace App\Filament\Resources\PRFEvents\Pages;

use App\Enums\PRFMorphType;
use App\Enums\PRFReportSummaryKind;
use App\Filament\Concerns\HasAlpineRelationManagerTabs;
use App\Filament\Resources\PRFEvents\PRFEventResource;
use App\Jobs\ReportSummary\CreateJob;
use App\Models\PRFEvent;
use App\Models\ReportSummary;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;

class ViewPRFEvent extends ViewRecord
{
    use HasAlpineRelationManagerTabs;

    protected static string $resource = PRFEventResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('generate_report')
                ->label('Generate report')
                ->icon('heroicon-o-sparkles')
                ->requiresConfirmation()
                ->modalDescription('AI drafts a report of this event from its registrations, speakers and recordings.')
                ->visible(fn(): bool => userCan(ReportSummary::permission('create')))
                ->action(function (PRFEvent $record): void {
                    CreateJob::dispatchSync([
                        'summarizable_type' => PRFMorphType::EVENT->value,
                        'summarizable_ulid' => $record->ulid,
                        'kind' => PRFReportSummaryKind::EVENT_REPORT->value,
                        'requested_by' => Auth::id(),
                    ]);
                    Notification::make()->success()->title('Report is being written')->send();
                }),
            EditAction::make(),
        ];
    }

    public static function canAccess(array $parameters = []): bool
    {
        return userCan(PRFEvent::permission('view'));
    }
}
