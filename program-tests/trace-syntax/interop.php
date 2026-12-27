<?php

declare(strict_types=1);

final class Interop
{
    /** @var resource */
    private static $calls;
    /** @var resource */
    private static $replies;

    public static function open(): void
    {
        self::$calls = fopen(getenv('INTEROP_CALLS'), 'w');
        self::$replies = fopen(getenv('INTEROP_REPLIES'), 'r');
        self::exec('program_started');
    }

    public static function exec(string $name, int|string|bool ...$args): string
    {
        $line = 0;
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (basename($frame['file'] ?? '') === 'main.php') {
                $line = $frame['line'];
                break;
            }
        }

        $fields = [$name, (string) $line];
        foreach ($args as $arg) {
            $fields[] = is_bool($arg) ? ($arg ? 'true' : 'false') : (string) $arg;
        }
        fwrite(self::$calls, implode("\t", $fields) . "\n");
        fflush(self::$calls);

        $reply = fgets(self::$replies);
        [$status, $value] = explode("\t", rtrim($reply === false ? '' : $reply, "\n"), 2) + [1 => ''];
        if ($status === 'done') {
            exit(0);
        }
        if ($status !== 'ok') {
            exit(1);
        }

        return $value;
    }
}

Interop::open();
