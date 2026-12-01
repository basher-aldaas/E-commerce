<?php

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\Formatter\JsonFormatter;

class StructuredLogging
{
    public function __invoke(Logger $logger): void
    {   //تحويل السجل الى شكل json
        //حذف جميع القيم قبل السرية تخزينه
        //الهاندلير هو الجزء المسؤل عن ارسال السجل الى وجهة معينة
        foreach ($logger->getHandlers() as $handler) {
            $handler->setFormatter(new JsonFormatter(JsonFormatter::BATCH_MODE_NEWLINES, true, false, true));
            $handler->pushProcessor(new RedactSecrets());
        }
    }
}
