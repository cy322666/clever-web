<?php

namespace App\Filament\Resources\Integrations\Sqns\Pages;

use App\Support\ErrorMessage;
use App\Filament\Resources\Integrations\Sqns\SqnsResource;
use App\Helpers\Actions\UpdateButton;
use App\Helpers\Traits\SyncAmoCRMPage;
use App\Models\Integrations\Sqns\Setting;
use App\Services\Sqns\BranchBilling;
use App\Services\Sqns\WebhookLifecycle;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class EditSqns extends EditRecord
{
    use SyncAmoCRMPage;

    protected static string $resource = SqnsResource::class;

    protected function getHeaderActions(): array
    {
        return [
            UpdateButton::activeUpdate($this->record),

            UpdateButton::amoCRMSyncButton(
                $this->record->amoAccount(true, 'sqns'),
                fn () => $this->amocrmUpdate(),
            ),

            $this->sqnsConnectionAction(),

            Action::make('history')
                ->label('История')
                ->icon('heroicon-o-list-bullet')
                ->url(SqnsResource::getUrl('visits')),
        ];
    }

    protected function sqnsConnectionAction(): Action
    {
        return Action::make('connect_sqns')
            ->label(fn (): string => $this->record->isConnected() ? 'Отключить SQNS' : 'Подключить SQNS')
            ->icon(fn (): string => $this->record->isConnected() ? 'heroicon-o-link-slash' : 'heroicon-o-link')
            ->color(fn (): string => $this->record->isConnected() ? 'danger' : 'warning')
            ->requiresConfirmation()
            ->modalHidden(fn (): bool => ! $this->record->isConnected())
            ->modalHeading('Отключить SQNS?')
            ->modalDescription('Webhook будет удалён из SQNS, загрузка визитов остановится.')
            ->modalSubmitActionLabel('Отключить SQNS')
            ->action(function (): void {
                $this->record->refresh();

                if ($this->record->isConnected()) {
                    $this->disconnectSqns();

                    return;
                }

                $this->connectSqns();
            });
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        unset($data['token'], $data['webhook_secret'], $data['webhook_key']);
        $data['password'] = null;

        $data['branch_settings'] = array_map(static function (array $branch): array {
            $branch['pipelines'] = Setting::branchPipelineIds($branch);
            unset($branch['pipeline_id']);

            return $branch;
        }, $data['branch_settings'] ?? []);

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        unset($data['connection_state']);

        if (blank($data['password'] ?? null)) {
            unset($data['password']);
        }

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return DB::transaction(function () use ($record, $data): Model {
            $billing = app(BranchBilling::class);
            $paidBranches = $billing->appFor($record, lock: true)?->sqnsPaidBranches() ?? 1;
            $setting = Setting::query()->lockForUpdate()->findOrFail($record->getKey());
            $billing->validateSettings($setting, $data['branch_settings'] ?? [], $paidBranches);

            return parent::handleRecordUpdate($record, $data);
        });
    }

    public function connectSqns(): void
    {
        try {
            $this->save(false, false);
            $this->record->refresh();
            app(WebhookLifecycle::class)->connect($this->record);
            $this->record->refresh();
            $this->refreshFormData(['organization_name', 'connected_at', 'last_error']);

            Notification::make()
                ->title('SQNS подключён, webhook зарегистрирован')
                ->success()
                ->send();
        } catch (Throwable $exception) {
            $this->record->forceFill(['last_error' => $exception->getMessage()])->save();

            Log::error('SQNS connection failed.', [
                'setting_id' => $this->record->id,
                'error' => $exception->getMessage(),
            ]);

            Notification::make()
                ->title('Не удалось подключить SQNS')
                ->body(ErrorMessage::forDisplay($exception->getMessage()))
                ->danger()
                ->send();
        }
    }

    public function disconnectSqns(): void
    {
        try {
            app(WebhookLifecycle::class)->disconnect($this->record);
            $this->record->refresh();
            $this->refreshFormData(['organization_name', 'connected_at', 'last_error']);

            Notification::make()
                ->title('SQNS отключён, webhook удалён')
                ->success()
                ->send();
        } catch (Throwable $exception) {
            $this->record->forceFill(['last_error' => $exception->getMessage()])->save();

            Log::error('SQNS disconnection failed.', [
                'setting_id' => $this->record->id,
                'error' => $exception->getMessage(),
            ]);

            Notification::make()
                ->title('Не удалось отключить SQNS')
                ->body(ErrorMessage::forDisplay($exception->getMessage()))
                ->danger()
                ->send();
        }
    }
}
