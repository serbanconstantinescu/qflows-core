<?php

namespace sys\eventloop;

//stream_select + pcntl
class EventLoopSelect extends EventLoop {

    //signals received, not handled yet
    protected array $pending = [];

    public function __construct() {
        pcntl_async_signals(true);
    }

    //timers and streams: read from $this->timers / $this->watch by once()
    protected function startTimer(int $id, float $sec, ?float $interval): void {
    }

    protected function stopTimer(int $id): void {
    }

    protected function watched(int $id): void {
    }

    protected function unwatched(int $id): void {
    }

    //only noted here: handled by once(), after stream_select() returns (it is interrupted)
    protected function installSignal(int $signo): void {
        pcntl_signal($signo, function($signo) {
            $this->pending[$signo] = true;
        });
    }

    protected function uninstallSignal(int $signo): void {
        unset($this->pending[$signo]);
        pcntl_signal($signo, SIG_DFL);
    }

    //wait for streams until the next timer, then signals, then due timers
    protected function once(): void {
        $now = hrtime(true) / 1e9;
        $timeout = $this->pending ? 0 : null;
        foreach ($this->timers as $t)
            $timeout = min($timeout ?? PHP_INT_MAX, max(0, $t['at'] - $now));

        $read = $write = [];
        foreach ($this->watch as $w) {
            if ($w['read'])
                $read[] = $w['stream'];
            if ($w['write'])
                $write[] = $w['stream'];
        }

        if ($read || $write) {
            $except = null;
            $sec = $timeout === null ? null : (int)$timeout;
            //false when a signal interrupts it
            if (@stream_select($read, $write, $except, $sec, $timeout === null ? null : (int)(($timeout - $sec) * 1e6))) {
                foreach ($read as $s)
                    $this->ready((int)$s, true, false);
                foreach ($write as $s)
                    $this->ready((int)$s, false, true);
            }
        } elseif ($timeout === null) {
            //only signals: a signal interrupts the sleep
            sleep(60);
        } elseif ($timeout > 0) {
            usleep((int)($timeout * 1e6));
        }

        foreach (array_keys($this->pending) as $signo) {
            unset($this->pending[$signo]);
            $this->signal($signo);
        }

        $now = hrtime(true) / 1e9;
        $due = array_filter($this->timers, fn($t) => $t['at'] <= $now);
        uasort($due, fn($a, $b) => $a['at'] <=> $b['at']);
        foreach (array_keys($due) as $id)
            $this->fire($id);
    }
}
