<?php

declare(strict_types=1);

/**
 * Sends each line of main.php that runs, and the variables each line changes,
 * to the caller. The instrumented program calls it.
 */
final class WorldsTrace
{
    private const LINE_LIMIT = 10000;
    private const VALUE_LIMIT = 100;
    private const ESCAPES = ['\\' => '\\\\', "\t" => '\t', "\n" => '\n', "\r" => '\r'];

    // PHP puts these in the program's variables itself.
    private const BUILT_IN = [
        'GLOBALS', '_GET', '_POST', '_COOKIE', '_FILES', '_SERVER', '_ENV', '_REQUEST', '_SESSION', 'argv', 'argc',
    ];

    /** @var resource */
    private static $calls;
    private static int $lines = 0;
    private static bool $stopped = false;
    private static bool $failed = false;

    /**
     * One run of a function, or the program itself: the line it is on, and its
     * variables as they were when it last looked.
     *
     * @var list<array{line: ?int, values: array<string, string>}>
     */
    private static array $scopes = [['line' => null, 'values' => []]];

    public static function start(): void
    {
        self::$calls = fopen((string) getenv('INTEROP_CALLS'), 'w');
        register_shutdown_function([self::class, 'finish']);
    }

    /** @param array<string, mixed> $variables */
    public static function line(int $line, array $variables): void
    {
        if (self::$stopped) {
            return;
        }
        $scope = array_key_last(self::$scopes);
        self::recordChanges($scope, $variables);
        // A loop's statement and its condition share a line, so the line
        // starts once for both, as does a loop written on one line.
        if (self::$scopes[$scope]['line'] === $line) {
            return;
        }
        if (++self::$lines > self::LINE_LIMIT) {
            self::$stopped = true;
            self::send('lines_stopped', $line);
            return;
        }
        self::send('line_started', $line);
        self::$scopes[$scope]['line'] = $line;
    }

    /** @param array<string, mixed> $parameters */
    public static function enter(int $line, array $parameters): void
    {
        self::$scopes[] = ['line' => $line, 'values' => []];
        if (!self::$stopped) {
            self::recordChanges(array_key_last(self::$scopes), $parameters);
        }
    }

    /**
     * The function's last line has no line after it, so its changes are sent
     * as it returns. A variable it shares with the program through "global"
     * is then up to date for the program too.
     *
     * @param array<string, mixed> $variables
     */
    public static function leave(array $variables): void
    {
        if (!self::$stopped) {
            self::recordChanges(array_key_last(self::$scopes), $variables);
        }
        array_pop(self::$scopes);
        if (count(self::$scopes) === 1) {
            foreach (self::shown($variables) as $name => $value) {
                if (array_key_exists($name, $GLOBALS) && self::text($GLOBALS[$name], 0) === $value) {
                    self::$scopes[0]['values'][$name] = $value;
                }
            }
        }
    }

    // bin/run-program.php catches an uncaught exception to report it, so it
    // tells the trace that the program failed.
    public static function failed(): void
    {
        self::$failed = true;
    }

    // The program's last line has no line after it, so its changes are sent
    // when the program ends without an error.
    public static function finish(): void
    {
        $error = error_get_last();
        if (self::$stopped || self::$failed || count(self::$scopes) !== 1 || ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_COMPILE_ERROR, E_CORE_ERROR], true))) {
            return;
        }
        self::recordChanges(0, $GLOBALS);
    }

    /** @param array<string, mixed> $variables */
    private static function recordChanges(int $scope, array $variables): void
    {
        foreach (self::shown($variables) as $name => $value) {
            if ((self::$scopes[$scope]['values'][$name] ?? null) === $value) {
                continue;
            }
            self::$scopes[$scope]['values'][$name] = $value;
            self::send('variable_changed', self::$scopes[$scope]['line'] ?? '', '$' . $name, $value);
        }
    }

    /**
     * @param array<string, mixed> $variables
     * @return array<string, string>
     */
    private static function shown(array $variables): array
    {
        $shown = [];
        foreach ($variables as $name => $value) {
            if (!in_array($name, self::BUILT_IN, true)) {
                $shown[(string) $name] = substr(self::text($value, 0), 0, self::VALUE_LIMIT);
            }
        }
        return $shown;
    }

    private static function text(mixed $value, int $depth): string
    {
        if (is_array($value)) {
            if ($depth > 1) {
                return '[...]';
            }
            $parts = [];
            foreach ($value as $key => $item) {
                $parts[] = array_is_list($value) ? self::text($item, $depth + 1) : var_export($key, true) . ' => ' . self::text($item, $depth + 1);
            }
            return '[' . implode(', ', $parts) . ']';
        }
        if (is_object($value)) {
            return $value::class;
        }
        if (is_float($value)) {
            return (string) $value;
        }
        return is_resource($value) ? 'resource' : var_export($value, true);
    }

    private static function send(string $name, string|int ...$fields): void
    {
        $line = '@' . $name;
        foreach ($fields as $field) {
            $line .= "\t" . strtr((string) $field, self::ESCAPES);
        }
        fwrite(self::$calls, $line . "\n");
        fflush(self::$calls);
    }
}
