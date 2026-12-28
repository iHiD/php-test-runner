![Smoke Test](https://github.com/exercism/php-test-runner/workflows/Smoke%20Test/badge.svg) ![Tooling image pushed](https://github.com/exercism/php-test-runner/workflows/Deploy/badge.svg)

# PHP Test Runner

This is the test runner for Exercism's v3 platform.
It meets the complete spec for testing all exercises.

## Basic components

### Docker image

The website uses isolated Docker images to run untrusted code in a sandbox.
The image provided by this repository consists of PHP 8.4.10 (PHPUnit 11).
All final assets are built into the image, because the image does not have network access once in use.

Includes PHP extensions: ds, intl

Default PHP modules available: Core, ctype, date, dom, fileinfo, filter, hash, iconv, json, libxml, mbstring, pcre, random, Reflection, SimpleXML, sodium, SPL, standard, tokenizer, xml, xmlreader, xmlwriter, zlib

### Test runner

Test running a solution is coordinated by a bash script at `bin/run.sh` taking 3 positional arguments:

```text
bin/run.sh <test-slug> <directory path to solution> <directory path for output>
```

This is what runs inside the production Docker image when students submit their code.

### Testing the test runner

In `./tests/` are golden tests to verify that the test runner behaves as expected.
The CI uses `bin/run-tests.sh` to execute them in the Docker image.

### Running tests locally

Recommended to easily test new test cases during development.
Use `bin/run-locally.sh <test-slug>` to run PHPUnit in your current shell and compare the resulting JSON to `expected_results.json`.
Make sure you have at least PHP 8.1 installed.

### Running tests in Docker locally

This is the recommended way to run all tests locally as they would run in production.
Use `bin/run-tests-in-docker.sh` to locally build and run all tests in the Docker image.
Use `bin/run-in-docker.sh <test-slug> <directory path to solution> <directory path for output>` for a single test run in the Docker image.

### Running a program

`bin/run-program.sh <directory path to program>` runs `main.php` in that directory once.
The caller sets `INTEROP_CALLS` and `INTEROP_REPLIES` to the paths of two named pipes before it starts the script, and the program's library uses them.
The program's output, error output and exit code are PHP's own.
`bin/run-program-tests.sh` tests the script with the program in `program-tests/maze`, and `bin/run-tests-in-docker.sh` runs it after the golden tests.

`bin/run-program.sh` starts by sending one line on the calls pipe, which names the runner's features: `@launched`, then `tests.results_per_test`, `tests.task_ids`, `programs.stdout`, `programs.executed_lines`, `programs.structured_errors` and `programs.stdout_per_line`, separated by tabs.

While the program runs, the runner sends each line of `main.php` before it runs, as `@line_started` and the line.
Before the next line starts, the runner sends each variable the last line changed, as `@variable_changed`, the line, the name with its `$` and the value as `var_export` shows it, cut to 100 characters.
A function's parameters are sent on its `function` line, and the changes made by a function's last line are sent as it returns.
A loop's condition, and a `for` loop's step, count as a run of the loop's line on each pass.
After 10,000 lines the runner sends `@lines_stopped` and the line, and the program carries on without being traced.

`bin/run-program.sh` starts PHP with `program/prepend.php` as its `auto_prepend_file`, and `bin/run-program.php` as its script.
`program/prepend.php` runs `program/stdout_per_line.php` and then `program/trace.php`.
`program/Instrumenter.php` parses `main.php` with nikic/php-parser, which PHPUnit brings into `vendor/`, and adds a call to `program/WorldsTrace.php` before each statement, without adding or moving a line.
`program/trace.php` then puts a stream wrapper in place, so that when `bin/run-program.php` requires `main.php`, PHP reads that copy from `main.php`'s own path, and `__DIR__`, `__FILE__` and the error messages are unchanged.
If PHP runs `main.php` itself as the script, `program/trace.php` includes the copy, and an uncaught exception's stack trace has one more frame, for `program/trace.php`.
If `main.php` doesn't parse, PHP runs it unchanged and the error is reported as below.

#### Errors (`programs.structured_errors`)

`bin/run-program.php` runs `main.php`.
When the program has a syntax error, throws something that nothing catches, or stops with a fatal error, it sends an `error_raised` event on the calls pipe.
PHP's message still goes to the error output, and the program exits with code 255.
The event's fields are the kind, the line of `main.php`, the type and the message.
The kind is `syntax` for an error that PHP finds before it runs the code, such as a parse error or a function declared twice, and `runtime` for the rest.
The type is the class of what was thrown, or `Fatal error` or `Parse error` for an error that isn't an exception.
After those come pairs of a name and a value: `file`, which is `main.php`, and `raw`, which is PHP's message without the folder the program is in.

After an exception, an `error_frame_added` event follows for each place in `main.php` that was running, innermost first.
Its fields are the line, the file and the function, which is empty at the top level.
If the exception is thrown in another file, such as the program's library, the line is the place in `main.php` that led there.

```
@error_raised	syntax	8	ParseError	syntax error, unexpected token "{"	file	main.php	raw	PHP Fatal error:  Uncaught ParseError: ...
```

```
@error_raised	runtime	9	DivisionByZeroError	Division by zero	file	main.php	raw	PHP Fatal error:  Uncaught DivisionByZeroError: ...
@error_frame_added	9	main.php	stepsLeft
@error_frame_added	15	main.php	walk
@error_frame_added	18	main.php	
```

A program that calls `exit`, or that the library stops after a failed call, sends no error.
#### Output (`programs.stdout_per_line`)

Each `echo`, `print` and `printf` reaches the caller as a `stdout_written` event on the calls pipe, in order with the world's calls.
The event's fields are the line of `main.php` that printed and the text.
A print from inside a function names the line in the function, and a print from another file names the line in `main.php` that led there.
The text goes to the pipe in place of the program's output.

```
@stdout_written	13	start\n
@stdout_written	9	walking\n
move	10
@stdout_written	15	a\tb\n
turn_left	15
@stdout_written	15	c\\1\n
```

`program/prepend.php` runs `program/stdout_per_line.php` before the tracing starts.
That file starts an output buffer with a chunk size of 1, so PHP hands it each piece of output as it is printed, and it finds the line with `debug_backtrace`.
An `echo` with several arguments sends one event for each, and so does each piece that `var_dump` prints.
The output of `system` and `passthru` passes through PHP's output, so it is sent too.
A write to `STDOUT` or `php://stdout`, and the output of a subprocess started with `proc_open`, still go to the program's output.

### PHPUnit extension

PHPUnit can natively output test results to various formats, but Exercism requires output in a special JSON format.
An extension to PHPUnit is located in `src` folder and registered in `phpunit.xml`.
It provides a tracer for PHPUnit events to produce the required JSON result.
The tracer incorporates `task_id` identification, test code inclusion, and user output dumping.
