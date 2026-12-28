<?php

declare(strict_types=1);

// bin/run-program.sh starts PHP with this file as its auto_prepend_file. The
// output buffer starts first, because program/trace.php replaces the file
// stream wrapper that program/stdout_per_line.php opens the calls pipe with.
require __DIR__ . '/stdout_per_line.php';
require __DIR__ . '/trace.php';
