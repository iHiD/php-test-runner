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

`bin/run-program.sh` starts by sending one line on the calls pipe, which names the runner's features: `@launched`, then `tests.results_per_test`, `tests.task_ids`, `programs.stdout` and `programs.stdout_per_line`, separated by tabs.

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

`bin/run-program.sh` starts PHP with `program/stdout_per_line.php` as its `auto_prepend_file`.
That file starts an output buffer with a chunk size of 1, so PHP hands it each piece of output as it is printed, and it finds the line with `debug_backtrace`.
An `echo` with several arguments sends one event for each, and so does each piece that `var_dump` prints.
The output of `system` and `passthru` passes through PHP's output, so it is sent too.
A write to `STDOUT` or `php://stdout`, and the output of a subprocess started with `proc_open`, still go to the program's output.

### PHPUnit extension

PHPUnit can natively output test results to various formats, but Exercism requires output in a special JSON format.
An extension to PHPUnit is located in `src` folder and registered in `phpunit.xml`.
It provides a tracer for PHPUnit events to produce the required JSON result.
The tracer incorporates `task_id` identification, test code inclusion, and user output dumping.
