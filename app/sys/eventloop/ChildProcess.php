<?php

namespace sys\eventloop;

/**
 * A child process on an EventLoop: proc_open with stdin and stdout as pipes (stderr inherited), a Stream each once started;
 * stdout is read as lines.
 *
 *   $p = new ChildProcess($loop, $cmd, fn($line) => ..., fn($code, $termSignal) => ...);
 *   if (!$p->start()) ...
 *   $p->stdin->write("NEWJOB:42\n");
 *
 * The exit is found on SIGCHLD (a handler of its own, removed at the exit) and when stdout closes; what is left on stdout is
 * read, the pipes are closed, then $onExit($code, $termSignal): $code null when killed by a signal. While it runs the loop is
 * held (run() does not return).
 */
class ChildProcess {

    public EventLoop $loop;
    public string $cmd;
    //set by start()
    public ?int $pid = null;
    public ?Stream $stdin = null;
    public ?Stream $stdout = null;

    //function(string $line)
    protected $onLine;
    //function(?int $code, ?int $termSignal)
    protected $onExit;

    protected $proc = null;
    //the SIGCHLD handler (also stdout's onClose)
    protected $reaper = null;

    public function __construct(EventLoop $loop, string $cmd, callable $onLine, callable $onExit) {
        $this->loop = $loop;
        $this->cmd = $cmd;
        $this->onLine = $onLine;
        $this->onExit = $onExit;
    }

    //false when it could not be started (or was started already)
    public function start(): bool {
        if ($this->proc)
            return false;
        //before the start, so that an early exit is not missed
        $this->reaper = $this->reap(...);
        $this->loop->addSignal(SIGCHLD, $this->reaper);

        $proc = @proc_open($this->cmd, [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ] ], $pipes);
        if (!is_resource($proc)) {
            $this->loop->removeSignal(SIGCHLD, $this->reaper);
            $this->reaper = null;
            return false;
        }

        $this->proc = $proc;
        $this->pid = proc_get_status($proc)['pid'];
        $this->stdin = new Stream($this->loop, $pipes[0]);
        $this->stdout = new Stream($this->loop, $pipes[1]);
        $this->loop->hold();
        $this->stdout->readLines($this->onLine, $this->reaper);
        return true;
    }

    public function kill(int $signo = SIGTERM): void {
        if ($this->proc)
            proc_terminate($this->proc, $signo);
    }

    public function isRunning(): bool {
        return $this->proc && proc_get_status($this->proc)['running'];
    }

    //on SIGCHLD (of any child) and when its stdout closes: finished when it exited
    protected function reap(): void {
        if (!$this->proc)
            return;
        $status = proc_get_status($this->proc);
        if ($status['running'])
            return;

        $proc = $this->proc;
        $this->proc = null;
        $this->loop->removeSignal(SIGCHLD, $this->reaper);
        $this->stdout->drain();
        $this->stdin->close();
        proc_close($proc);
        $this->loop->release();

        ($this->onExit)($status['signaled'] ? null : $status['exitcode'], $status['signaled'] ? $status['termsig'] : null);
    }
}
