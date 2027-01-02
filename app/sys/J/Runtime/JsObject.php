<?php

declare(strict_types=1);

namespace sys\J\Runtime;

/** A plain JavaScript object. No prototype chain: properties are own properties only. */
final class JsObject
{
    //CLD: 2027-01-02T12:00:00+02:00: for Interpreter::nest(): how deep this was put into others, how many levels it holds (itself included)
    public int $level = 0;
    public int $height = 1;

    /** @param array<string|int, mixed> $props */
    public function __construct(public array $props = [])
    {
    }

    public function __destruct()
    {
        Release::later($this->props);
    }
}
