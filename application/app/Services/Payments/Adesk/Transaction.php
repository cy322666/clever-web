<?php

namespace App\Services\Payments\Adesk;

use App\Services\Payments\Money;
use DateTimeImmutable;
use InvalidArgumentException;

final class Transaction
{
    // v1 may omit importedId. Only accept our exact reference, never a bare lead number or INN.
    public static function reference(array $row): ?string
    {
        if (filled($row['importedId'] ?? null)) {
            return (string) $row['importedId'];
        }

        return preg_match('/\[(clever:[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})\]/D', $row['description'] ?? '', $matches)
            ? $matches[1] : null;
    }

    public static function income(array $row): ?array
    {
        if (! in_array($row['type'] ?? null, [1, '1', 'income'], true)
            || ($row['isTransfer'] ?? false) || ($row['isSplitted'] ?? false)
            || ! in_array(data_get($row, 'bankAccount.currency', 'RUR'), ['RUR', 'RUB'], true)) {
            return null;
        }
        $bank = (int) (data_get($row, 'bankAccount.id') ?? $row['bankAccountId'] ?? 0);
        $planned = $row['isPlanned'] ?? null;
        if ($bank <= 0 || empty($row['id']) || ! in_array($planned, [true, false, 0, 1], true)) {
            throw new AdeskException('Недостаточно данных об операции Adesk.');
        }
        try {
            $amount = Money::minor($row['amount'] ?? null);
        } catch (InvalidArgumentException) {
            throw new AdeskException('Ошибка суммы поступления Adesk.', false);
        }
        if ($amount === 0) {
            return null;
        }

        return [
            'external_id' => (int) $row['id'], 'imported_id' => self::reference($row),
            'bank_id' => $bank, 'contractor_id' => data_get($row, 'contractor.id') ?? $row['contractorId'] ?? null,
            'project_id' => data_get($row, 'project.id') ?? $row['projectId'] ?? null,
            'planned' => (bool) $planned, 'amount' => $amount, 'date' => self::date($row), 'removed' => false,
        ];
    }

    private static function date(array $row): string
    {
        foreach ([$row['dateIso'] ?? '', $row['date'] ?? ''] as $date) {
            foreach (['Y-m-d', 'Y.m.d', 'd.m.Y'] as $format) {
                $parsed = DateTimeImmutable::createFromFormat('!'.$format, $date);
                if ($parsed && $parsed->format($format) === $date) {
                    return $parsed->format('Y-m-d');
                }
            }
        }

        throw new AdeskException('Не удалось определить дату операции Adesk.');
    }
}
