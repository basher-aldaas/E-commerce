<?php

namespace App\Metrics;

use App\Messaging\Outbox\OutboxMessage;
use Prometheus\CollectorRegistry;
use Prometheus\RenderTextFormat;

class Metrics
{
    private const NAMESPACE = 'ecommerce';

    public function __construct(private readonly CollectorRegistry $registry) {}

    //ارجاع البيانات حسب counter, histegram,serverErrors
    public function recordRequest(string $method, string $route, int $status, float $seconds): void
    {
        $this->registry
            ->getOrRegisterCounter(self::NAMESPACE, 'http_requests_total', 'HTTP requests handled by this instance', ['method', 'route', 'status'])
            ->inc([$method, $route, (string) $status]);

        $this->registry
            ->getOrRegisterHistogram(
                self::NAMESPACE,
                'http_request_duration_seconds',
                'Time from the request reaching PHP until the response was ready',
                ['method', 'route'],
                config('metrics.duration_buckets'),
            )
            ->observe($seconds, [$method, $route]);

        if ($status >= 500) {
            $this->serverErrors()->inc();
        }
    }

    private function serverErrors(): \Prometheus\Counter
    {
        return $this->registry->getOrRegisterCounter(self::NAMESPACE, 'http_server_errors_total', 'HTTP 5xx responses of this instance');
    }

    // دالة يستدعيها الموقع من خلال مسار get/.matrics
    public function render(): string
    {
        // Read now, at scrape time: a count, not something to add up per request.
        // Every instance reports the same value: query it with max().
        $this->registry
            ->getOrRegisterGauge(self::NAMESPACE, 'outbox_pending_messages', 'Outbox messages not yet published to RabbitMQ')
            ->set(OutboxMessage::query()->whereNull('published_at')->count());

        // يضمن إنو العدّاد موجود بقيمة 0 قبل أول خطأ (incBy(0) ما بيغيّر القيمة)
        $this->serverErrors()->incBy(0);

        return (new RenderTextFormat())->render($this->registry->getMetricFamilySamples());
    }
}
