<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Megaplan\MegaplanClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

final class MegaplanClientTest extends TestCase
{
    public function test_currency_check_uses_app_token_and_documented_endpoint(): void
    {
        Http::preventStrayRequests();
        $url = 'https://clever-test.megaplan.ru/api/v3/currency';
        $data = [['contentType' => 'Currency', 'id' => '1']];
        Http::fake([$url => Http::response([
            'meta' => ['status' => 200, 'errors' => []],
            'data' => $data,
        ])]);

        $client = new MegaplanClient('clever-test.megaplan.ru', 'test-token');

        $this->assertSame($data, $client->currencies());
        Http::assertSent(fn (Request $request) =>
            $request->method() === 'GET'
            && $request->url() === $url
            && $request->hasHeader('Authorization', 'Bearer test-token')
        );
        Http::assertSentCount(1);
    }

    public function test_external_host_is_rejected(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        $this->expectException(InvalidArgumentException::class);

        new MegaplanClient('clever-test.megaplan.ru.example.org', 'test-token');
    }

    public function test_api_error_with_http_200_is_not_treated_as_success(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://clever-test.megaplan.ru/api/v3/currency' => Http::response([
            'meta' => ['status' => 403, 'errors' => ['Forbidden']],
            'data' => [],
        ])]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Megaplan returned an invalid or unsuccessful API response.');

        (new MegaplanClient('clever-test.megaplan.ru', 'test-token'))->currencies();
    }

    public function test_redirect_is_not_a_successful_connection(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://clever-test.megaplan.ru/api/v3/currency' =>
            Http::response('', 302, ['Location' => 'https://example.org/'])]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Megaplan HTTP error (302).');

        (new MegaplanClient('clever-test.megaplan.ru', 'test-token'))->currencies();
    }
}
