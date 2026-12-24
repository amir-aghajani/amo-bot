<?php

declare(strict_types=1);

namespace App\Core\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Takes the values of a statement the database refused (Redact::statement()) out of what a line is made of, before the
 * line is put together: a failure's message is still by itself then, and nothing said after it is lost.
 */
final class StatementProcessor implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        $context = $record->context;
        array_walk_recursive($context, static function (mixed &$value): void {
            if (is_string($value)) {
                $value = Redact::statement($value);
            }
        });

        return $record->with(message: Redact::statement($record->message), context: $context);
    }
}
