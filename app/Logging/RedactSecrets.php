<?php

namespace App\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
class RedactSecrets implements ProcessorInterface
{
    //القيمة البديلة بدل الكلمة الحساساة
    public const MASK = '[REDACTED]';

    private const SECRET_KEY = '/pass(word|wd)?|secret|token|authorization|api[-_]?key|cookie|jwt|credential|cvv|card[-_]?number/i';

    //تحديد اسماء الحقول الحساسة
    private const SECRET_TEXT = [
        '/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i' => 'Bearer '.self::MASK,
        '/\beyJ[A-Za-z0-9_-]*\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+/' => self::MASK,
        '/\b((?:password|passwd|pwd|secret|token|api[-_]?key)["\']?\s*[=:]\s*["\']?)[^\s&"\',}]+/i' => '$1'.self::MASK,
    ];

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: self::text($record->message),
            context: self::scrub($record->context),
            extra: self::scrub($record->extra),
        );
    }

    //البحث عن الكلمات السرية في  المصفوفات والمصفوفات المتداخلة
    public static function scrub(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::SECRET_KEY, $key) === 1) {
                $data[$key] = self::MASK;
            } elseif (is_array($value)) {
                $data[$key] = self::scrub($value);
            } elseif (is_string($value)) {
                $data[$key] = self::text($value);
            }
        }

        return $data;
    }

    public static function text(string $value): string
    {
        return preg_replace(array_keys(self::SECRET_TEXT), array_values(self::SECRET_TEXT), $value) ?? $value;
    }
}
