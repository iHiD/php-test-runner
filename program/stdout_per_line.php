<?php

// PHP runs this before main.php, because bin/run-program.sh names it as the
// auto_prepend_file. It sends each piece of the program's output to the caller,
// with the line of main.php that printed it, in place of the output itself.

declare(strict_types=1);

(static function (): void {
    $calls_path = getenv('INTEROP_CALLS');
    if ($calls_path === false || $calls_path === '') {
        return;
    }
    $calls = fopen($calls_path, 'w');
    $main = realpath('main.php');

    // A chunk size of 1 makes PHP call the handler for each echo, print or
    // printf as it happens, so the events stay in order with the world's calls.
    ob_start(static function (string $text) use ($calls, $main): string {
        if ($text === '') {
            return '';
        }
        $line = '';
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (isset($frame['file']) && $frame['file'] === $main) {
                $line = (string) $frame['line'];
                break;
            }
        }
        $escaped = strtr($text, ["\\" => "\\\\", "\t" => "\\t", "\n" => "\\n", "\r" => "\\r"]);
        fwrite($calls, "@stdout_written\t{$line}\t{$escaped}\n");
        fflush($calls);

        return '';
    }, 1);
})();
