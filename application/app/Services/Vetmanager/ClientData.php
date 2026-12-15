<?php

namespace App\Services\Vetmanager;

class ClientData
{
    /** @param array<string, mixed> $attributes */
    public function __construct(public readonly string $id, private readonly array $attributes) {}

    public function name(): string
    {
        $name = self::personName($this->attributes);

        return $name !== '' ? $name : 'Клиент Ветменеджера #'.($this->id ?: 'unknown');
    }

    /**
     * @return array<int, string>
     */
    public function phones(): array
    {
        $client = $this->attributes;
        $prefix = preg_replace('/\D+/', '', (string) ($client['phone_prefix'] ?? '')) ?: '';
        $result = [];

        foreach (['cell_phone', 'home_phone', 'work_phone'] as $key) {
            $phone = self::formatPhone((string) ($client[$key] ?? ''), $prefix);
            $compare = self::comparablePhone($phone);

            if ($phone && $compare && ! array_key_exists($compare, $result)) {
                $result[$compare] = $phone;
            }
        }

        return array_values($result);
    }

    public function email(): ?string
    {
        $email = mb_strtolower(trim((string) ($this->attributes['email'] ?? '')));

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    public static function comparablePhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        if (! is_string($digits) || strlen($digits) < 10) {
            return null;
        }

        return substr($digits, -10);
    }

    private static function formatPhone(string $phone, string $prefix): ?string
    {
        $phone = trim($phone);
        $digits = preg_replace('/\D+/', '', $phone);

        if (! is_string($digits) || strlen($digits) < 7) {
            return null;
        }

        if (str_starts_with($phone, '+')) {
            return '+'.$digits;
        }

        if ($prefix === '7' && strlen($digits) === 11 && str_starts_with($digits, '8')) {
            return '+7'.substr($digits, 1);
        }

        if ($prefix !== '' && strlen($digits) <= 10 && ! str_starts_with($digits, $prefix)) {
            $digits = $prefix.$digits;
        }

        return '+'.$digits;
    }

    /**
     * @param  array<string, mixed>  $person
     */
    public static function personName(array $person): string
    {
        return collect(['last_name', 'first_name', 'middle_name'])
            ->map(fn (string $key): string => trim((string) ($person[$key] ?? '')))
            ->filter()
            ->implode(' ');
    }
}
