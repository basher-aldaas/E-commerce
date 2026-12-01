<?php

namespace App\Http\Controllers\Realtime;

use App\Http\Controllers\Controller;
use App\Http\Responses\Response;
use Illuminate\Http\JsonResponse;


class BroadcastingConfigController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $pusher = config('broadcasting.connections.pusher');
        $enabled = config('broadcasting.default') === 'pusher' && filled($pusher['key'] ?? null);

        return Response::Success(
            data: [
                'enabled' => $enabled,
                'driver' => 'pusher',
                'key' => $enabled ? $pusher['key'] : null,
                'cluster' => $enabled ? ($pusher['options']['cluster'] ?? 'mt1') : null,
                'auth_endpoint' => '/broadcasting/auth',
            ],
            message: 'Broadcasting configuration',
        )->header('Cache-Control', 'no-store');
    }
}
