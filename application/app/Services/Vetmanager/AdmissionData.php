<?php

namespace App\Services\Vetmanager;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Throwable;

class AdmissionData
{
    /**
     * @param  array<string, mixed>  $admission
     */
    public function __construct(
        public readonly array $admission,
        public readonly string $timezone,
    ) {}

    public function id(): string
    {
        return trim((string) ($this->admission['id'] ?? ''));
    }

    public function clientId(): string
    {
        return trim((string) ($this->admission['client_id'] ?? data_get($this->admission, 'client.id', '')));
    }

    public function patientId(): string
    {
        return trim((string) ($this->admission['patient_id'] ?? data_get($this->admission, 'pet.id', '')));
    }

    public function clinicId(): string
    {
        return trim((string) ($this->admission['clinic_id'] ?? ''));
    }

    public function doctorId(): string
    {
        return trim((string) ($this->admission['user_id'] ?? data_get($this->admission, 'doctor_data.id', '')));
    }

    public function status(): string
    {
        return trim((string) ($this->admission['status'] ?? ''));
    }

    public function confirmation(): string
    {
        return mb_strtolower(trim((string) ($this->admission['confirmation'] ?? '')));
    }

    public function stageKey(string $eventName = ''): string
    {
        $status = mb_strtolower($this->status());

        if ($eventName === 'admissionDelete' || $status === 'deleted') {
            return 'delete';
        }

        if ($this->confirmation() === 'cancelled') {
            return 'cancel';
        }

        if (
            $this->confirmation() === 'confirmed'
            || in_array($eventName, ['admissionConfirm', 'admissionConfirmed'], true)
        ) {
            return 'confirm';
        }

        if (
            in_array($status, ['directed', 'in_treatment', 'accepted'], true)
            || in_array($eventName, ['admissionDirected', 'admissionInTreatment', 'admissionAccepted'], true)
        ) {
            return 'came';
        }

        return 'wait';
    }

    public function description(): string
    {
        return trim((string) ($this->admission['description'] ?? ''));
    }

    public function amount(): float
    {
        $value = preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', (string) ($this->admission['invoices_sum'] ?? '0'));
        $value = str_replace(',', '.', (string) $value);

        return is_numeric($value) ? round((float) $value, 2) : 0.0;
    }

    public function admissionDate(): ?CarbonImmutable
    {
        $value = trim((string) ($this->admission['admission_date'] ?? ''));

        if ($value === '' || str_starts_with($value, '0000-00-00')) {
            return null;
        }

        try {
            new DateTimeZone($this->timezone);

            return CarbonImmutable::parse($value, $this->timezone);
        } catch (Throwable) {
            return null;
        }
    }

    public function client(): ClientData
    {
        return new ClientData($this->clientId(), (array) data_get($this->admission, 'client', []));
    }

    public function clientName(): string
    {
        return $this->client()->name();
    }

    public function patientName(): string
    {
        $name = trim((string) (data_get($this->admission, 'pet.alias') ?? data_get($this->admission, 'patient.alias') ?? ''));

        return $name !== '' ? $name : 'Питомец #'.($this->patientId() ?: 'unknown');
    }

    public function doctorName(): string
    {
        $name = ClientData::personName((array) data_get($this->admission, 'doctor_data', []));

        return $name !== '' ? $name : trim((string) data_get($this->admission, 'doctor_data.nickname', ''));
    }

    /** @return array<int, string> */
    public function phones(): array
    {
        return $this->client()->phones();
    }

    public function email(): ?string
    {
        return $this->client()->email();
    }

    public function leadName(): string
    {
        $date = $this->admissionDate()?->format('d.m.Y H:i');
        $name = collect([
            '[VM#'.$this->id().']',
            $date,
            $this->patientName(),
            '-',
            $this->clientName(),
        ])->filter(fn (?string $part): bool => filled($part))->implode(' ');

        return mb_strlen($name) > 250 ? mb_substr($name, 0, 250) : $name;
    }

    public static function comparablePhone(?string $phone): ?string
    {
        return ClientData::comparablePhone($phone);
    }
}
