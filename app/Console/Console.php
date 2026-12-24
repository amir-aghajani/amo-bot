<?php

declare(strict_types=1);

namespace App\Console;

use App\Core\Logging\Redact;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `bin/console` as Symfony makes it, but for a failure no command caught: it is printed with every one it came from, and
 * an HTTP client's names the address it called — a bot's token in it —, so each message is redacted (Redact) as a log
 * line is. A terminal's output, and a cron's mail of it, get pasted into issues too.
 */
final class Console extends ConsoleApplication
{
    public function __construct(string $name, string $version)
    {
        parent::__construct($name, $version);
        // PHP would print an \Error itself, as it is.
        $this->setCatchErrors(true);
    }

    /** The messages are changed in the failure itself: Symfony breaks a long one into lines, a token across two. */
    public function renderThrowable(\Throwable $e, OutputInterface $output): void
    {
        for ($failure = $e; $failure !== null; $failure = $failure->getPrevious()) {
            $message = new \ReflectionProperty($failure instanceof \Error ? \Error::class : \Exception::class, 'message');
            $message->setValue($failure, Redact::text($failure->getMessage()));
        }

        parent::renderThrowable($e, $output);
    }
}
