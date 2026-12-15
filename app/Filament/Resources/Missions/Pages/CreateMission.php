<?php

namespace App\Filament\Resources\Missions\Pages;

use App\Filament\Resources\Missions\MissionResource;
use App\Jobs\Mission\AttachDefaultCoursesJob;
use App\Models\Mission;
use Filament\Resources\Pages\CreateRecord;

class CreateMission extends CreateRecord
{
    protected static string $resource = MissionResource::class;

    protected function afterCreate(): void
    {
        $mission = $this->getRecord();
        assert($mission instanceof Mission);

        AttachDefaultCoursesJob::dispatchSync($mission);
    }

    public static function canAccess(array $parameters = []): bool
    {
        return userCan(Mission::permission('create'));
    }
}
