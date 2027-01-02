<?php

declare(strict_types=1);

namespace sys\J\Runtime;

/**
 * CLD: 2027-01-02T12:00:00+02:00: frees lists / objects nested in one another one after the other. PHP frees them by recursion in C: from ~100,000 levels (less with a
 * smaller stack) that is a segmentation fault, which ends the worker. Interpreter::nest() caps the depth of what a script nests step by step, but it looks only at the
 * two values it puts together, so parts that are deep already can still make more.
 */
final class Release
{
    /** @var list<array> */
    private static array $pending = [];
    private static bool $busy = false;

    /** $held: what an object being destroyed holds, taken from it, so its own release goes no deeper */
    public static function later(array &$held): void
    {
        if ($held === []) {
            return;
        }
        self::$pending[] = $held;
        $held = [];
        if (self::$busy) {
            return;
        }
        self::$busy = true;
        while (self::$pending !== []) {
            array_pop(self::$pending); // the objects only held there are destroyed here: their later() adds to $pending
        }
        self::$busy = false;
    }
}
