<?php

namespace App\Http\Middleware;

use App\Logging\CorrelationId;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;


class AssignCorrelationId
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = CorrelationId::accept($request->headers->get(CorrelationId::HEADER)) ?? (string) Str::uuid();

        CorrelationId::set($id);

        //تابع تنفيذ الريكويست وبس يخلص جيبو وخزنه بالريبونس
        $response = $next($request);

        //اخر شي عروض الهيدر مع الريسبونس
        $response->headers->set(CorrelationId::HEADER, $id);

        return $response;
    }
}
