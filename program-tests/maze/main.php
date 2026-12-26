<?php

declare(strict_types=1);

require_once __DIR__ . '/maze.php';

move();
if (canMove()) {
    turnLeft();
} else {
    turnRight();
}

echo "finished\n";
exit(3);
