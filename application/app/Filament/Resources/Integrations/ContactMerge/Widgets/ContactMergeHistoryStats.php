<?php

namespace App\Filament\Resources\Integrations\ContactMerge\Widgets;

use App\Models\Integrations\ContactMerge\Operation;
use App\Models\Integrations\ContactMerge\Setting;
use App\Services\ContactMerge\Discovery;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Livewire\Attributes\Locked;

final class ContactMergeHistoryStats extends StatsOverviewWidget
{
    #[Locked]
    public int $settingId;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = '30s';

    protected $listeners = [
        'contact-merge-history-cleared' => '$refresh',
        'contact-merge-history-updated' => '$refresh',
    ];

    protected function getStats(): array
    {
        $user = auth()->user();
        abort_unless($user?->active, 403);
        $setting = Setting::query()->where('user_id', $user->getKey())
            ->with('account:id,user_id,amo_account_id,subdomain')->findOrFail($this->settingId);

        $indexed = 0;
        $counts = [];
        $confirmed = 0;
        if ($setting->account?->amo_account_id && (int) $setting->account->user_id === (int) $user->getKey()) {
            $indexed = app(Discovery::class)->stats($setting)['indexed_contacts'];
            $groups = Operation::historyRows($setting)->toBase()
                ->selectRaw('status, count(*) as total, count(event_id) as confirmed')
                ->groupBy('status')->get();
            $counts = $groups->pluck('total', 'status')->all();
            foreach ($groups as $group) {
                // A merge remains confirmed while undo is pending and after the contacts are restored.
                $confirmed += in_array($group->status, ['merged', 'undo_queued', 'undo_verifying', 'undone'], true)
                    ? (int) $group->total : (int) $group->confirmed;
            }
        }

        $failed = (int) ($counts['failed'] ?? 0);
        $review = (int) ($counts['review'] ?? 0);

        return [
            Stat::make('Контактов в индексе', $indexed)
                ->icon('heroicon-o-circle-stack')->description('По действующим правилам'),
            Stat::make('Найдено при анализе', $counts['analyzed'] ?? 0)
                ->icon('heroicon-o-magnifying-glass')->description('Пар контактов'),
            Stat::make('Подтверждённые склейки', $confirmed)
                ->icon('heroicon-o-user-group')->description('Отменено '.($counts['undone'] ?? 0)),
            Stat::make('Требуют внимания', $failed + $review)
                ->icon('heroicon-o-exclamation-triangle')->color($failed + $review > 0 ? 'warning' : 'gray')
                ->description("Ошибок {$failed} · На проверке {$review}"),
        ];
    }
}
