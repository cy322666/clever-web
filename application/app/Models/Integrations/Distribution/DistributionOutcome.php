<?php

namespace App\Models\Integrations\Distribution;

enum DistributionOutcome: string
{
    case Pending = 'pending';
    case Disabled = 'disabled';
    case MissingQueue = 'missing_queue';
    case EmptyQueue = 'empty_queue';
    case InvalidShares = 'invalid_shares';
    case NoPositiveShares = 'no_positive_shares';
    case Inactive = 'inactive';
    case Paused = 'paused';
    case MissingSchedule = 'missing_schedule';
    case OffShift = 'off_shift';
    case PausedOrOffShift = 'paused_or_off_shift';
    case Unavailable = 'unavailable';
    case MissingLead = 'missing_lead';
    case DispatchFailed = 'dispatch_failed';
    case CrmAccess = 'crm_access';
    case CrmError = 'crm_error';
    case ProcessingFailed = 'processing_failed';

    public function description(): ?string
    {
        return match ($this) {
            self::Pending => null,
            self::Disabled => 'Распределение выключено',
            self::MissingQueue => 'Очередь не найдена',
            self::EmptyQueue => 'В очереди нет сотрудников',
            self::InvalidShares => 'Проверьте доли сотрудников: в сумме должно быть 100%',
            self::NoPositiveShares => 'У всех доступных сотрудников доля 0%',
            self::Inactive => 'В очереди нет активных сотрудников',
            self::Paused => 'Сотрудники приостановили приём сделок',
            self::MissingSchedule => 'График не настроен',
            self::OffShift => 'Никто не на смене',
            self::PausedOrOffShift => 'Часть сотрудников на паузе, остальные вне смены',
            self::Unavailable => 'Нет доступных сотрудников',
            self::MissingLead => 'Сделка не найдена в amoCRM',
            self::DispatchFailed => 'Не удалось запустить распределение',
            self::CrmAccess => 'Нет доступа к amoCRM',
            self::CrmError => 'Ошибка при обращении к amoCRM',
            self::ProcessingFailed => 'Ошибка обработки сделки',
        };
    }
}
