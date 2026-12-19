<?php

namespace sys\eventloop;

/**
 * A stream resource (a socket, a pipe, STDIN / STDOUT) read and written through an EventLoop, without blocking.
 *
 *   $s = new Stream($loop, $conn);
 *   $s->readLines(fn($line) => ..., fn() => ...);
 *   $s->write("OK\n");
 *
 * - readLines: read and split into lines (trimmed, empty ones skipped); at EOF it is closed, a last line without a newline is
 *   still delivered, then $onEnd is called
 * - read: read in chunks, as they come; at EOF it is no longer read and $onEnd is called, but left open (a peer that only
 *   shut down its writing may still be answered): closed with close() or end(). A stream read as lines can be switched to it
 * - drain: what it has now is read (the callbacks called), then it is at its end, as at EOF; e.g. a child's stdout once it
 *   exited: a process it started may keep it open
 * - write / end: buffered; a write to a closed peer is dropped; end(): what is buffered is written, then it is closed and
 *   $onClosed called; buffered(): the bytes not sent yet
 * - close: at once: no longer read or written (what is buffered is dropped), closed; no callbacks
 */
class Stream {

    public EventLoop $loop;
    public $resource;

    //read: as lines (true) or chunks (false); null: not read
    protected ?bool $lines = null;
    //what came after the last newline
    protected string $buffer = '';
    //function(string $lineOrChunk)
    protected $onData = null;
    protected $onEnd = null;

    //written, not sent yet
    protected string $out = '';
    protected bool $ending = false;
    protected $onClosed = null;

    public function __construct(EventLoop $loop, $resource) {
        $this->loop = $loop;
        $this->resource = $resource;
        stream_set_blocking($resource, false);
    }

    public function readLines(callable $onLine, ?callable $onEnd = null): void {
        $this->startReading(true, $onLine, $onEnd);
    }

    public function read(callable $onChunk, ?callable $onEnd = null): void {
        $this->startReading(false, $onChunk, $onEnd);
    }

    protected function startReading(bool $lines, callable $onData, ?callable $onEnd): void {
        $this->lines = $lines;
        $this->buffer = '';
        $this->onData = $onData;
        $this->onEnd = $onEnd;
        $this->loop->addReadStream($this->resource, fn() => $this->readSome());
    }

    //one read; false when nothing was read (nothing there yet, or at its end)
    protected function readSome(): bool {
        if ($this->lines === null)
            return false;
        $chunk = @fread($this->resource, 65536);
        if ($chunk === false || ($chunk === '' && feof($this->resource))) {
            $this->readEnd();
            return false;
        }
        if ($chunk === '')
            return false;

        if (!$this->lines) {
            ($this->onData)($chunk);
            return true;
        }
        $this->buffer .= $chunk;
        while ($this->lines && ($nl = strpos($this->buffer, "\n")) !== false) {
            $line = trim(substr($this->buffer, 0, $nl));
            $this->buffer = substr($this->buffer, $nl + 1);
            if ($line !== '')
                ($this->onData)($line);
        }
        return true;
    }

    //at its end: no longer read; read as lines, it is closed and its last line (no newline) delivered; then onEnd
    protected function readEnd(): void {
        $lines = $this->lines;
        $onData = $this->onData;
        $onEnd = $this->onEnd;
        $this->lines = $this->onData = $this->onEnd = null;
        $this->loop->removeReadStream($this->resource);
        if ($lines) {
            $this->close();
            $rest = trim($this->buffer);
            if ($rest !== '')
                $onData($rest);
        }
        $this->buffer = '';
        if ($onEnd)
            $onEnd();
    }

    public function drain(): void {
        while ($this->lines !== null && $this->readSome());
        if ($this->lines !== null)
            $this->readEnd();
    }

    public function write(string $data): void {
        if ($this->ending || !is_resource($this->resource))
            return;
        $this->out .= $data;
        $this->flush();
    }

    public function end(?callable $onClosed = null): void {
        if ($this->ending)
            return;
        $this->ending = true;
        $this->onClosed = $onClosed;
        $this->flush();
    }

    public function buffered(): int {
        return strlen($this->out);
    }

    public function close(): void {
        $this->lines = null;
        $this->out = '';
        $this->loop->removeReadStream($this->resource);
        $this->loop->removeWriteStream($this->resource);
        if (is_resource($this->resource))
            fclose($this->resource);
    }

    //what the stream takes now; the rest when it is writable again
    protected function flush(): void {
        while ($this->out !== '') {
            $n = @fwrite($this->resource, $this->out);
            //the peer is gone: what is left is dropped
            if ($n === false) {
                $this->out = '';
                break;
            }
            if ($n === 0)
                break;
            $this->out = substr($this->out, $n);
        }

        if ($this->out !== '') {
            $this->loop->addWriteStream($this->resource, fn() => $this->flush());
            return;
        }
        $this->loop->removeWriteStream($this->resource);
        if ($this->ending) {
            $onClosed = $this->onClosed;
            $this->onClosed = null;
            //a socket is also read, and is then not
            $this->close();
            if ($onClosed)
                $onClosed();
        }
    }
}
