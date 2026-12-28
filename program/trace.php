<?php

declare(strict_types=1);

// bin/run-program.sh starts PHP with this file as its auto_prepend_file. It
// runs an instrumented copy of main.php, read from main.php's own path, so
// the program's __DIR__, __FILE__ and error messages are unchanged. PHP would
// then run main.php itself, so this file ends the script once the copy has
// finished. When PHP runs bin/run-program.php, that file includes the copy.

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'PhpParser\\')) {
        require __DIR__ . '/../vendor/nikic/php-parser/lib/' . str_replace('\\', '/', $class) . '.php';
    }
});
require __DIR__ . '/Instrumenter.php';
require __DIR__ . '/WorldsTrace.php';

/**
 * Serves the instrumented source as main.php for the one include below, then
 * gives the file wrapper back before the program runs.
 */
final class InstrumentedSource
{
    public static string $source = '';

    /** @var resource|null */
    public $context;
    private int $position = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        stream_wrapper_restore('file');
        return true;
    }

    public function stream_read(int $count): string
    {
        $chunk = substr(self::$source, $this->position, $count);
        $this->position += strlen($chunk);
        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen(self::$source);
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return ['size' => strlen(self::$source)];
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return false;
    }

    public function stream_close(): void
    {
    }
}

(static function (): void {
    $path = realpath('main.php');
    $instrumented = $path === false ? null : Instrumenter::instrument((string) file_get_contents($path));
    if ($instrumented === null) {
        // main.php doesn't parse, or isn't there, so PHP runs it and reports that.
        return;
    }
    InstrumentedSource::$source = $instrumented;
    WorldsTrace::start();
    stream_wrapper_unregister('file');
    stream_wrapper_register('file', InstrumentedSource::class);
    $GLOBALS['__worlds_trace_main'] = $path;
})();

// When bin/run-program.php is the script, its require of main.php reads the copy.
if (isset($__worlds_trace_main) && basename((string) $_SERVER['SCRIPT_FILENAME']) === 'main.php') {
    unset($__worlds_trace_main);
    include realpath('main.php');
    exit(0);
}
unset($__worlds_trace_main);
