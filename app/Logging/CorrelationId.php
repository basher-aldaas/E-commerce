<?php

namespace App\Logging;

use Illuminate\Support\Facades\Context;

final class CorrelationId
{
    public const HEADER = 'X-Correlation-ID';

    public const GRPC_METADATA = 'x-correlation-id';

    private const KEY = 'correlation_id';

    // نفس القاعدة بـ Nginx وخدمة المستودع: أي قيمة تانية من العميل منرفضها
    // (منع حقن أسطر بالسجلات أو قيم ضخمة) ومنولّد id جديد
    private const PATTERN = '/^[A-Za-z0-9._:-]{8,128}$/';

    public static function accept(mixed $value): ?string
    {
        return is_string($value) && preg_match(self::PATTERN, $value) === 1 ? $value : null;
    }

    public static function current(): ?string
    {
        return Context::get(self::KEY);
    }

    public static function set(string $id): void
    {
        Context::add(self::KEY, $id);
    }


    public static function within(?string $id, callable $work): mixed
    {
        $previous = self::current();
        self::replace(self::accept($id));

        try {
            return $work();
        } finally {
            self::replace($previous);
        }
    }

    private static function replace(?string $id): void
    {
        $id === null ? Context::forget(self::KEY) : Context::add(self::KEY, $id);
    }
}
