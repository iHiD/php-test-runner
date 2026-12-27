<?php

declare(strict_types=1);

require_once __DIR__ . '/maze.php';

function fail(): void
{
    throw new RuntimeException("Stop here");
}

fail();
