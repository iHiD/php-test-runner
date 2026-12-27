<?php

declare(strict_types=1);

require_once __DIR__ . '/maze.php';

function walk(int $steps): void
{
    for ($step = 1; $step <= $steps; $step++) {
        move();
    }
    $walked = $steps * 2;
}

function nextCount(int $n): int
{
    return $n + 1;
}

$total = nextCount(2);
walk($total);
turnLeft();
$name = "a\tb";
