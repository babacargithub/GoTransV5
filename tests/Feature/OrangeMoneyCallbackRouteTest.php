<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrangeMoneyCallbackRouteTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function orangeMoneyCallbackUrlProvider(): array
    {
        return [
            'v4 url registered with Orange Money' => ['/go_travel_v4/public/api/mobile/payment/om/success'],
            'v5 url' => ['/go_travel_v5/public/api/mobile/payment/om/success'],
        ];
    }

    #[DataProvider('orangeMoneyCallbackUrlProvider')]
    public function test_callback_url_reaches_the_orange_money_handler(string $callbackUrl): void
    {
        Log::spy();

        $this->postJson($callbackUrl)
            ->assertOk()
            ->assertContent('OM url called');

        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message) => str_starts_with($message, 'OM payment failed, the data object does not contain all fields'))
            ->once();
    }
}
