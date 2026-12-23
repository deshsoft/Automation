<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use App\Services\Connectors\GoogleHttp;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HttpSettingsTest extends TestCase
{
    public function test_outgoing_requests_can_be_forced_to_ipv4(): void
    {
        config(['services.http.force_ipv4' => true]);
        $this->app->instance(Factory::class, new Factory);
        Http::clearResolvedInstances();

        (new AppServiceProvider($this->app))->boot();

        $this->assertSame('v4', Http::getOptions()['force_ip_resolve'] ?? null);
    }

    public function test_ipv4_is_not_forced_by_default(): void
    {
        $this->assertArrayNotHasKey('force_ip_resolve', Http::getOptions());
    }

    public function test_google_calls_retry_over_ipv4_when_the_connection_times_out(): void
    {
        Http::fake(['oauth2.googleapis.com/*' => Http::sequence()
            ->pushFailedConnection('cURL error 28: Connection timed out after 10000 milliseconds')
            ->push(['access_token' => 'fresh', 'expires_in' => 3600])]);

        $response = GoogleHttp::client()->asForm()->post('https://oauth2.googleapis.com/token', ['grant_type' => 'refresh_token']);

        $this->assertSame('fresh', $response->json('access_token'));
        Http::assertSentCount(2);
    }
}
