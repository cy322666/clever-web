<?php

declare(strict_types=1);

namespace App\Services\Megaplan;

use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;

/**
 * Cloud Megaplan API v3 connection.
 *
 * Application tokens are issued by Megaplan, not derived from a user's password.
 * See https://dev.megaplan.ru/apiv3/index.html
 */
final class MegaplanClient
{
    private readonly string $baseUrl;

    public function __construct(
        string $accountHost,
        #[SensitiveParameter] private readonly string $applicationToken,
    ) {
        $accountHost = strtolower(trim($accountHost));

        // Never send the application token to an arbitrary installation URL.
        // On-premises installations require their own explicit trust configuration.
        if (! preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.megaplan\.ru\z/D', $accountHost)) {
            throw new InvalidArgumentException('Expected a cloud Megaplan account host.');
        }

        if ($applicationToken === '' || preg_match('/[\x00-\x20\x7f]/', $applicationToken)) {
            throw new InvalidArgumentException('Invalid Megaplan application token.');
        }

        $this->baseUrl = 'https://'.$accountHost.'/api/v3/';
    }

    /**
     * Read-only connection check against a documented API v3 resource.
     *
     * @return array<mixed>
     */
    public function currencies(): array
    {
        $response = Http::withToken($this->applicationToken)
            ->acceptJson()
            ->withOptions(['allow_redirects' => false])
            ->connectTimeout(10)
            ->timeout(60)
            ->get($this->baseUrl.'currency');

        if (! $response->successful()) {
            throw new RuntimeException('Megaplan HTTP error ('.$response->status().').');
        }

        $body = $response->json();

        if (! is_array($body) || ! is_array($body['meta'] ?? null)
            || (string) ($body['meta']['status'] ?? '') !== '200'
            || ! empty($body['meta']['errors'])
            || ! is_array($body['data'] ?? null)) {
            // Do not include upstream response bodies or credentials in exceptions.
            throw new RuntimeException('Megaplan returned an invalid or unsuccessful API response.');
        }

        return $body['data'];
    }
}
