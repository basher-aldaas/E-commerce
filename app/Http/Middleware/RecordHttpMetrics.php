<?php

namespace App\Http\Middleware;

use App\Metrics\Metrics;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class RecordHttpMetrics
{
    public function __construct(private readonly Metrics $metrics) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! config('metrics.enabled') || $request->is(...config('metrics.skip_paths'))) {
            return $response;
        }

        //بجيب بداية البدأ ب الطلب والمسار
        $started = (float) ($request->server('REQUEST_TIME_FLOAT') ?: microtime(true));
        $route = $request->route()?->uri();

        try {
            $this->metrics->recordRequest(
                $request->method(),
                $route === null ? 'unmatched' : '/'.ltrim($route, '/'),
                $response->getStatusCode(),
                max(0.0, microtime(true) - $started),
            );
        } catch (Throwable $e) {
            // المقاييس ما لازم توقف الطلب: إذا Redis واقف منكمّل ومنسجّل تحذير
            Log::warning('Request metrics not recorded', ['error' => $e->getMessage()]);
        }

        return $response;
    }
}
