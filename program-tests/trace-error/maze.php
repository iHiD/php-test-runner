<?php

declare(strict_types=1);

require_once __DIR__ . '/interop.php';

function move(): void
{
    Interop::exec('move');
}

function turnLeft(): void
{
    Interop::exec('turn_left');
}

function turnRight(): void
{
    Interop::exec('turn_right');
}

function canMove(): bool
{
    return Interop::exec('can_move') === 'true';
}
