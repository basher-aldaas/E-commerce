<?php

namespace App\Providers;

use App\Grpc\Warehouse\WarehouseClient;
use App\Messaging\Outbox\OutboxPublisher;
use App\Messaging\RabbitMq\RabbitMqOutboxPublisher;
use App\Services\Warehouse\DisabledWarehouseGateway;
use App\Services\Warehouse\GrpcWarehouseGateway;
use App\Services\Warehouse\WarehouseGateway;
use Grpc\ChannelCredentials;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Prometheus\CollectorRegistry;
use Prometheus\Storage\InMemory;
use Prometheus\Storage\Redis as PrometheusRedis;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Requirement 4: the outbox relay keeps one RabbitMQ connection open.
        $this->app->singleton(OutboxPublisher::class, RabbitMqOutboxPublisher::class);

        //اذا خدمة المستودع غير مفعلة لا يحاول الاتصال بال grpc
        $this->app->singleton(WarehouseGateway::class, function () {
            if (! config('warehouse.enabled')) {
                return new DisabledWarehouseGateway();
            }

            return new GrpcWarehouseGateway(
                new WarehouseClient(config('warehouse.target'), [
                    'credentials' => ChannelCredentials::createInsecure(),
                ] + config('warehouse.channel', [])),
                config('warehouse.read_timeout_ms'),
                config('warehouse.write_timeout_ms'),
                config('warehouse.release_timeout_ms'),
                config('warehouse.connect_timeout_ms'),
            );
        });

        // Requirement 6: where the Prometheus counters are kept (config/metrics.php).
        // Redis connects on first use, so a request that records nothing never connects.
        $this->app->singleton(CollectorRegistry::class, function () {
            if (config('metrics.storage') === 'memory') {
                return new CollectorRegistry(new InMemory(), false);
            }

            // كل نسخة بمفاتيحها، فـ /metrics على app2 بترجع أرقام app2 بس
            PrometheusRedis::setPrefix(config('metrics.prefix'));

            return new CollectorRegistry(new PrometheusRedis(config('metrics.redis')), false);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // `php artisan serve` only forwards a fixed allow-list of environment
        // variables to its child PHP server; everything else is dropped, so
        // environment overrides set outside .env are ignored and Laravel falls
        // back to the .env value. Forward the DB overrides so the dev server
        // honours them.
        ServeCommand::$passthroughVariables = array_merge(ServeCommand::$passthroughVariables, [
            'DB_CONNECTION',
            'DB_HOST',
            'DB_PORT',
            'DB_DATABASE',
            'DB_USERNAME',
            'DB_PASSWORD',
        ]);

        // General API limit: per user when authenticated, otherwise per IP address.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(
            (int) config('app.api_rate_limit_per_minute')
        )->by($request->user()?->getAuthIdentifier() ?: $request->ip()));
    }
}
