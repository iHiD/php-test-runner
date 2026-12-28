<?php

// Runs a student's main.php, and sends its error to the caller as data if it fails.
// The caller's calls pipe is in INTEROP_CALLS. PHP still logs the error to the
// error output, and the program exits with code 255, as it does without this file.

declare(strict_types=1);

const RUN_PROGRAM_MAIN = 'main.php';

function run_program_escape(string|int|null $field): string
{
    return strtr((string) $field, ['\\' => '\\\\', "\t" => '\\t', "\n" => '\\n', "\r" => '\\r']);
}

function run_program_send(string $name, string|int|null ...$fields): void
{
    $calls = getenv('INTEROP_CALLS');
    if ($calls === false || $calls === '') {
        return;
    }
    $pipe = fopen($calls, 'w');
    fwrite($pipe, implode("\t", ['@' . $name, ...array_map('run_program_escape', $fields)]) . "\n");
    fclose($pipe);
}

function run_program_raise(string $kind, ?int $line, string $type, string $message, string $raw): void
{
    run_program_send('error_raised', $kind, $line, $type, $message, 'file', RUN_PROGRAM_MAIN, 'raw', $raw);
}

// The places in main.php that were running, innermost first, each with the function it is in.
// A trace entry is a call: its file and line are where the call was made, and its function
// is the one that was called. So the function at each place is the one in the entry below it.
function run_program_stack(Throwable $error, string $path): array
{
    $trace = $error->getTrace();
    $places = [['file' => $error->getFile(), 'line' => $error->getLine()], ...$trace];
    // An error in a built-in function, such as intdiv, is placed on the line that called it.
    if (isset($trace[0]['file']) && [$trace[0]['file'], $trace[0]['line']] === [$error->getFile(), $error->getLine()]) {
        $places[0] = [];
    }
    $stack = [];
    foreach ($places as $index => $place) {
        if (($place['file'] ?? null) !== $path) {
            continue;
        }
        $call = $trace[$index] ?? [];
        $function = ($call['file'] ?? null) === __FILE__ ? '' : ($call['class'] ?? '') . ($call['type'] ?? '') . ($call['function'] ?? '');
        $stack[] = ['line' => $place['line'], 'function' => $function];
    }
    return $stack;
}

function run_program_report(Throwable $error, string $path): void
{
    // The stack trace's lines for this file are left out, because the student never sees it.
    $trace = preg_replace('/^#\d+ ' . preg_quote(__FILE__, '/') . '.*\n/m', '', (string) $error);
    $number = 0;
    $trace = preg_replace_callback('/^#\d+ /m', static function () use (&$number) {
        return '#' . $number++ . ' ';
    }, $trace);
    $raw = "PHP Fatal error:  Uncaught {$trace}\n  thrown in {$error->getFile()} on line {$error->getLine()}";
    error_log($raw);
    $raw = str_replace(dirname($path) . '/', '', $raw);

    if ($error instanceof ParseError && $error->getFile() === $path) {
        run_program_raise('syntax', $error->getLine(), get_class($error), $error->getMessage(), $raw);
        return;
    }

    $stack = run_program_stack($error, $path);
    run_program_raise('runtime', $stack[0]['line'] ?? null, get_class($error), $error->getMessage(), $raw);
    foreach ($stack as $frame) {
        run_program_send('error_frame_added', $frame['line'], RUN_PROGRAM_MAIN, $frame['function']);
    }
}

// A fatal error that isn't an exception, such as a function declared twice, can't be
// caught. PHP runs this once it has logged it.
function run_program_report_fatal_error(string $path): void
{
    $error = error_get_last();
    if ($error === null || !($error['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR))) {
        return;
    }
    $kind = $error['type'] & (E_PARSE | E_COMPILE_ERROR) ? 'syntax' : 'runtime';
    $type = $error['type'] === E_PARSE ? 'Parse error' : 'Fatal error';
    $line = $error['file'] === $path ? $error['line'] : null;
    $message = str_replace(dirname($path) . '/', '', $error['message']);
    $raw = str_replace(dirname($path) . '/', '', "PHP {$type}:  {$error['message']} in {$error['file']} on line {$error['line']}");
    run_program_raise($kind, $line, $type, $message, $raw);
}

// main.php runs in this file's global scope, so the path is a constant, which
// the trace of the program's variables leaves out.
define('RUN_PROGRAM_PATH', getcwd() . '/' . RUN_PROGRAM_MAIN);
$_SERVER['argv'] = $argv = [RUN_PROGRAM_MAIN];
$_SERVER['argc'] = $argc = 1;
register_shutdown_function('run_program_report_fatal_error', RUN_PROGRAM_PATH);

try {
    require RUN_PROGRAM_PATH;
} catch (Throwable $run_program_error) {
    if (class_exists('WorldsTrace', false)) {
        WorldsTrace::failed();
    }
    run_program_report($run_program_error, RUN_PROGRAM_PATH);
    exit(255);
}
