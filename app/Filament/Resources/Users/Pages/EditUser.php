<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make()->visible(fn() => userCan(User::permission('view'))),
            DeleteAction::make()->visible(
                fn(User $record): bool => (
                    userCan(User::permission('delete')) && !UserResource::isSharedAccount($record)
                ),
            ),
            ForceDeleteAction::make()->visible(
                fn(User $record): bool => (
                    userCan(User::permission('forceDelete')) && !UserResource::isSharedAccount($record)
                ),
            ),
            RestoreAction::make()->visible(
                fn(User $record): bool => (
                    userCan(User::permission('restore')) && !UserResource::isSharedAccount($record)
                ),
            ),
        ];
    }

    public static function canAccess(array $parameters = []): bool
    {
        return userCan(User::permission('edit'));
    }
}
