<?php

namespace sys\eventloop;

//the daemon's event loop, in place of ReactPHP (event-loop, stream, child-process) and evenement
/**
 * Event loop: timers, stream readiness, signals. EventLoop::create() picks the backend, as ReactPHP's
 * Factory::construct() does: EventLoopUv (libuv, ext-uv) when there, else EventLoopSelect (stream_select + pcntl).
 *
 * - timers: callbacks get the timer id
 * - addReadStream / addWriteStream: raw readiness, the callback gets the stream and reads / writes it itself; a stream is
 *   removed from both before it is closed
 * - signals: several handlers per signal, removed by identity
 * - hold / release: something outside the loop to wait for (a ChildProcess while it runs)
 * Buffered reading and writing (lines, chunks): Stream. Child processes: ChildProcess.
 *
 * run() returns after stop(), or when nothing is left to wait for (SIGCHLD, used for the children, does not count;
 * a ChildProcess holds the loop instead); it can be called again.
 */
abstract class EventLoop {

    protected bool $running = false;

    //id => [ at (seconds, hrtime), interval (null: once), cb ]
    protected array $timers = [];
    protected int $timerId = 0;

    //watched streams: (int)stream => [ stream, read cb, write cb ]
    protected array $watch = [];

    //signo => [ handlers ]
    protected array $signals = [];

    //hold() not released yet
    protected int $holds = 0;

    public static function create(): EventLoop {
        if (function_exists('uv_loop_new'))
            return new EventLoopUv();
        return new EventLoopSelect();
    }

    //-------------------------------------------------------------------
    //the backend
    abstract protected function startTimer(int $id, float $sec, ?float $interval): void;
    abstract protected function stopTimer(int $id): void;
    //the stream's callbacks in $this->watch changed (watched) or it has none left (unwatched, before it is removed)
    abstract protected function watched(int $id): void;
    abstract protected function unwatched(int $id): void;
    abstract protected function installSignal(int $signo): void;
    abstract protected function uninstallSignal(int $signo): void;
    //one iteration: wait for something, handle it
    abstract protected function once(): void;

    //-------------------------------------------------------------------
    //timers
    public function addTimer(float $sec, callable $cb): int {
        return $this->timer($sec, null, $cb);
    }

    public function addPeriodicTimer(float $sec, callable $cb): int {
        return $this->timer($sec, $sec, $cb);
    }

    public function cancelTimer(int $id): void {
        if (!isset($this->timers[$id]))
            return;
        $this->stopTimer($id);
        unset($this->timers[$id]);
    }

    protected function timer(float $sec, ?float $interval, callable $cb): int {
        $id = ++$this->timerId;
        $this->timers[$id] = [ 'at' => hrtime(true) / 1e9 + $sec, 'interval' => $interval, 'cb' => $cb ];
        $this->startTimer($id, $sec, $interval);
        return $id;
    }

    protected function fire(int $id): void {
        if (!isset($this->timers[$id]))
            return;
        $t = $this->timers[$id];
        if ($t['interval'] === null)
            $this->cancelTimer($id);
        else
            $this->timers[$id]['at'] = max($t['at'] + $t['interval'], hrtime(true) / 1e9);
        ($t['cb'])($id);
    }

    //-------------------------------------------------------------------
    //streams
    public function addReadStream($stream, callable $cb): void {
        $this->watchStream($stream, 'read', $cb);
    }

    public function removeReadStream($stream): void {
        $this->watchStream($stream, 'read', null);
    }

    public function addWriteStream($stream, callable $cb): void {
        $this->watchStream($stream, 'write', $cb);
    }

    public function removeWriteStream($stream): void {
        $this->watchStream($stream, 'write', null);
    }

    //read or write callback of a stream set ($cb) or removed (null); the stream is no longer watched when it has neither
    protected function watchStream($stream, string $kind, ?callable $cb): void {
        $id = (int)$stream;
        if ($cb === null && !isset($this->watch[$id]))
            return;
        $this->watch[$id] ??= [ 'stream' => $stream, 'read' => null, 'write' => null ];
        $this->watch[$id][$kind] = $cb;

        if (!$this->watch[$id]['read'] && !$this->watch[$id]['write']) {
            $this->unwatched($id);
            unset($this->watch[$id]);
            return;
        }
        $this->watched($id);
    }

    //the stream's callbacks for what is ready
    protected function ready(int $id, bool $read, bool $write): void {
        $stream = $this->watch[$id]['stream'] ?? null;
        if ($read && isset($this->watch[$id]['read']))
            ($this->watch[$id]['read'])($stream);
        if ($write && isset($this->watch[$id]['write']))
            ($this->watch[$id]['write'])($stream);
    }

    //-------------------------------------------------------------------
    //signals
    public function addSignal(int $signo, callable $cb): void {
        if (empty($this->signals[$signo]))
            $this->installSignal($signo);
        $this->signals[$signo][] = $cb;
    }

    public function removeSignal(int $signo, callable $cb): void {
        $k = array_search($cb, $this->signals[$signo] ?? [], true);
        if ($k === false)
            return;
        array_splice($this->signals[$signo], $k, 1);
        if (!empty($this->signals[$signo]))
            return;
        unset($this->signals[$signo]);
        $this->uninstallSignal($signo);
    }

    protected function signal(int $signo): void {
        foreach ($this->signals[$signo] ?? [] as $cb)
            $cb($signo);
    }

    //-------------------------------------------------------------------
    //run
    public function run(): void {
        $this->running = true;
        while ($this->running && $this->alive())
            $this->once();
        $this->running = false;
    }

    public function stop(): void {
        $this->running = false;
    }

    //run() does not return (unless stopped) until each hold() is released
    public function hold(): void {
        $this->holds++;
    }

    public function release(): void {
        $this->holds = max(0, $this->holds - 1);
    }

    //something to wait for: timers, streams, holds, signals other than SIGCHLD
    protected function alive(): bool {
        return $this->timers || $this->watch || $this->holds || array_diff_key($this->signals, [ SIGCHLD => true ]);
    }
}
