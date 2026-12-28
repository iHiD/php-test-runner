<?php

declare(strict_types=1);

require_once __DIR__ . '/maze.php';

function walk(): void
{
    echo "walking\n";
    move();
}

echo "start\n";
walk();
print("a\tb\n"); turnLeft(); printf("%s\\%d\n", 'c', 1);
fwrite(STDOUT, "to the output\n");
