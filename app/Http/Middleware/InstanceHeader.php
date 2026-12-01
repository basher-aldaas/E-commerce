<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class  InstanceHeader
{
    public function handle(Request $request, Closure $next): Response
    {
        // النسخ الثلاثة بتكتب بنفس ملف السجل: كل سطر بيحمل اسم النسخة يلي كتبتو
        Log::shareContext(['instance' => (string) config('app.instance')]);

        $response = $next($request);

        $response->headers->set('X-Instance', (string) config('app.instance'));

        return $response;
    }
}
