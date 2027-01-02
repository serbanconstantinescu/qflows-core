<?php

declare(strict_types=1);

namespace sys\J\Runtime;

/** A JavaScript array (reference semantics, unlike PHP arrays). Holes are stored as Undefined. */
final class JsArray
{
    //CLD: 2027-01-02T12:00:00+02:00: for Interpreter::nest(): how deep this was put into others, how many levels it holds (itself included)
    public int $level = 0;
    public int $height = 1;

    //$props: named properties besides the items (read-only for scripts; e.g. index, input, groups of a regular expression match)
    /**
     * @param list<mixed> $items
     * @param array<string, mixed> $props
     */
    public function __construct(public array $items = [], public array $props = [])
    {
    }

    public function __destruct()
    {
        Release::later($this->items);
    }
}
