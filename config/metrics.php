<?php

return [
    //تفعيل جمع المقاييس
    'enabled' => (bool) env('METRICS_ENABLED', true),

    // تخزين المقاييس في الكاش
    'storage' => env('METRICS_STORAGE', 'redis'),

    'redis' => [
        'host' => env('REDIS_HOST', '127.0.0.1'),
        'port' => (int) env('REDIS_PORT', 6379),
        'password' => env('REDIS_PASSWORD'),
        // 0 = app data, 1 = cache (Cache::flush empties it), 2 = metrics only
        'database' => (int) env('METRICS_REDIS_DB', 2),
        'timeout' => 0.2,
        'read_timeout' => '1',
        'persistent_connections' => false,
    ],

    //تحديد اسماء المفاتيح التي تخزن في الريدس مع اضافة سابقة الن
    'prefix' => 'ecommerce_metrics:'.env('APP_INSTANCE', gethostname() ?: 'unknown').':',

    //تحديد الفئات الزمنية التاي سيتم قياس استجابة الطلبات لها مثل كم طلب ستجاب خلال 0ز05 ثانية او اقل
    'duration_buckets' => [0.05, 0.1, 0.25, 0.5, 1, 2.5, 5, 10],

    // لا تحسب الطلبات يلي عم تروح للمسارين
    'skip_paths' => ['metrics', 'up'],

];
