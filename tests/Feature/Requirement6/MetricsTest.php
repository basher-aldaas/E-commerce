<?php

namespace Tests\Feature\Requirement6;

use App\Metrics\Metrics;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Prometheus\CollectorRegistry;
use Prometheus\Exception\StorageException;
use Prometheus\Storage\InMemory;
use Tests\TestCase;

/**
 * Requirement 6: every request is counted with its route pattern and status and
 * timed; GET /metrics serves them in Prometheus' text format. phpunit.xml keeps
 * the counters in memory (METRICS_STORAGE=memory), never in the app's Redis.
 */
class MetricsTest extends TestCase
{
    private function scrape(): string
    {
        $response = $this->get('/metrics');
        $response->assertOk();
        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));

        return $response->getContent();
    }

    public function test_a_request_is_counted_with_its_route_pattern_status_and_duration(): void
    {
        $this->getJson('/api/v1/products')->assertUnauthorized();
        $this->getJson('/api/v1/products')->assertUnauthorized();

        $text = $this->scrape();

        $this->assertStringContainsString('ecommerce_http_requests_total{method="GET",route="/api/v1/products",status="401"} 2', $text);
        $this->assertStringContainsString('ecommerce_http_request_duration_seconds_count{method="GET",route="/api/v1/products"} 2', $text);
        $this->assertMatchesRegularExpression('/ecommerce_http_request_duration_seconds_bucket\{method="GET",route="\/api\/v1\/products",le="0.5"\} \d/', $text);
    }

    public function test_the_route_label_is_the_pattern_not_the_url_and_unknown_urls_share_one_label(): void
    {
        $this->getJson('/api/v1/products/999999');
        $this->getJson('/api/v1/products/888888');
        $this->getJson('/no-such-page-1');
        $this->getJson('/no-such-page-2');

        $text = $this->scrape();

        $this->assertStringNotContainsString('999999', $text);
        // No token: 401, but the route is already known, so both ids share one pattern.
        $this->assertMatchesRegularExpression('/route="\/api\/v1\/products\/\{[a-z_]+\}",status="401"\} 2/', $text);
        $this->assertStringContainsString('route="unmatched",status="404"} 2', $text);
    }

    public function test_errors_are_counted_by_status(): void
    {
        // A malformed JSON body is rejected by the API (4xx), not counted as 200.
        $this->call('POST', '/api/v1/auth/login', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], '{bad');

        $this->assertMatchesRegularExpression('/route="\/api\/v1\/auth\/login",status="4\d\d"\} 1/', $this->scrape());
    }

    public function test_the_5xx_counter_exists_at_zero_before_the_first_error_and_counts_5xx_only(): void
    {
        $this->assertMatchesRegularExpression('/^ecommerce_http_server_errors_total 0$/m', $this->scrape());

        Route::get('/test-500', fn () => abort(500));
        Route::get('/test-503', fn () => abort(503));
        $this->get('/test-500');
        $this->get('/test-503');
        $this->getJson('/api/v1/products'); // 401: not a server error

        $this->assertMatchesRegularExpression('/^ecommerce_http_server_errors_total 2$/m', $this->scrape());
    }

    public function test_the_scrape_itself_and_the_healthcheck_are_not_counted(): void
    {
        $this->get('/up');
        $this->get('/metrics');

        $text = $this->scrape();

        $this->assertStringNotContainsString('route="/metrics"', $text);
        $this->assertStringNotContainsString('route="/up"', $text);
    }

    public function test_the_scrape_reports_the_pending_outbox_messages(): void
    {
        $this->assertMatchesRegularExpression('/^ecommerce_outbox_pending_messages \d+$/m', $this->scrape());
    }

    public function test_a_broken_metrics_store_never_breaks_the_request(): void
    {
        $this->app->instance(CollectorRegistry::class, new CollectorRegistry(new class extends InMemory
        {
            public function updateCounter(array $data): void
            {
                throw new StorageException('Redis is down');
            }
        }, false));
        $this->app->forgetInstance(Metrics::class);
        Log::spy();

        $this->getJson('/api/v1/products')->assertUnauthorized();

        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => $message === 'Request metrics not recorded')->once();
    }
}
