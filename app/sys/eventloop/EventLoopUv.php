<?php

namespace sys\eventloop;

//libuv (ext-uv)
class EventLoopUv extends EventLoop {

    protected $uv;

    //uv handles: timer id => timer, (int)stream => poll, signo => signal
    protected array $uvTimers = [];
    protected array $uvPolls = [];
    protected array $uvSignals = [];

    public function __construct() {
        $this->uv = \uv_loop_new();
    }

    protected function startTimer(int $id, float $sec, ?float $interval): void {
        //libuv's "now" is the start of this iteration: brought up to date, a callback may have taken a while
        \uv_update_time($this->uv);
        $this->uvTimers[$id] = \uv_timer_init($this->uv);
        \uv_timer_start($this->uvTimers[$id], max(0, (int)round($sec * 1000)),
            $interval === null ? 0 : max(1, (int)round($interval * 1000)), fn() => $this->fire($id));
    }

    protected function stopTimer(int $id): void {
        //a timer that fired once is stopped already: uv_timer_stop warns (an ErrorException in V)
        if (\uv_is_active($this->uvTimers[$id]))
            \uv_timer_stop($this->uvTimers[$id]);
        \uv_close($this->uvTimers[$id]);
        unset($this->uvTimers[$id]);
    }

    //(re)start the poll with the events the stream has callbacks for
    protected function watched(int $id): void {
        $w = $this->watch[$id];
        $this->uvPolls[$id] ??= \uv_poll_init($this->uv, $w['stream']);
        \uv_poll_start($this->uvPolls[$id], ($w['read'] ? \UV::READABLE : 0) | ($w['write'] ? \UV::WRITABLE : 0),
            fn($poll, $status, $events) => $this->polled($id, $status, $events));
    }

    protected function unwatched(int $id): void {
        \uv_poll_stop($this->uvPolls[$id]);
        \uv_close($this->uvPolls[$id]);
        unset($this->uvPolls[$id]);
    }

    protected function polled(int $id, int $status, int $events): void {
        if (!isset($this->watch[$id]))
            return;
        //on an error libuv stops polling and may report no events: polled again, both callbacks find the EOF or the error themselves
        if ($status !== 0) {
            $events = \UV::READABLE | \UV::WRITABLE;
            $this->watched($id);
        }
        $this->ready($id, (bool)($events & \UV::READABLE), (bool)($events & \UV::WRITABLE));
    }

    protected function installSignal(int $signo): void {
        $this->uvSignals[$signo] = \uv_signal_init($this->uv);
        \uv_signal_start($this->uvSignals[$signo], fn() => $this->signal($signo), $signo);
    }

    protected function uninstallSignal(int $signo): void {
        \uv_signal_stop($this->uvSignals[$signo]);
        \uv_close($this->uvSignals[$signo]);
        unset($this->uvSignals[$signo]);
    }

    protected function once(): void {
        \uv_run($this->uv, \UV::RUN_ONCE);
    }

    public function stop(): void {
        if ($this->running)
            \uv_stop($this->uv);
        parent::stop();
    }
}
