<?php

namespace App\Http\Controllers;

use App\Metrics\Metrics;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Prometheus\RenderTextFormat;
use Throwable;

class MetricsController
{
    public function __invoke(Metrics $metrics): Response
    {
        try {
            return response($metrics->render(), 200, ['Content-Type' => RenderTextFormat::MIME_TYPE]);
        } catch (Throwable $e) {
            // A failed scrape shows up in Prometheus (up == 0) instead of empty numbers.
            Log::error('Metrics could not be read', ['error' => $e->getMessage()]);

            return response('metrics unavailable', 503, ['Content-Type' => 'text/plain']);
        }
    }
}
