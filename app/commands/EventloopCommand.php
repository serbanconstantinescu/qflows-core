<?php

//checks sys\eventloop (EventLoop, Stream, ChildProcess) the way DaemonCommand uses it; no database, no daemon
/*
    app/v.php eventloop::run [--select] [--verbose]
	in about 4 s:
	- timers: one fires once, a periodic one (0.1 s) cancelled at 0.55 s fired 5 times, one cancelled before it fires does not fire
	- signals: two handlers of SIGUSR1 both called, one removed, then only the other
	- streams (socket pairs): 1 MB written without blocking (buffered()), read in chunks, end() (closed once sent: onClosed),
	  the reader's end left open, then close(); close() of a writer drops what is buffered, the peer read as lines gets the
	  rest (a last line without a newline) and is closed at its end
	- a TCP listener on 127.0.0.1 (a free port) accepted with addReadStream, its connections a Stream read as lines;
	  the last line comes without a newline, at close
	- 2 workers (this command with --worker, a ChildProcess each) over stdin/stdout, the daemon's protocol: IDLE, NEWJOB:<id>, BUSY:<id>, DONE:<id>,
	  PING/PONG, EXIT; jobs: j1..j4 (0.2 s), big (a 1 MB line to the master), exit (EXIT, then end of its stdout: exit code 0),
	  crash (exit code 3), hang (never returns: KILLJOB from a second connection, SIGTERM, SIGKILL 2 s later, as kill_worker);
	  a worker that exits is replaced
	- the master gone: a second master (--orphan) starts a worker, says its pid once it is idle and is killed with SIGKILL;
	  the worker finds its stdin closed and exits (looked for with posix_kill 0, every 0.1 s, up to 3 s)
	- the daemon's shutdown: SIGTERM to itself stops the loop, the workers get SIGTERM, the loop is run again (0.1 s at a time,
	  up to 5 s) until they exited, with code 0
	--select   EventLoopSelect even when ext-uv is there (master and workers); without it EventLoop::create() picks
	--verbose  what the master receives
	exits with 1 when a check fails
    app/v.php eventloop::run --worker [--select]     a worker (started by the master)
    app/v.php eventloop::run --orphan [--select]     a master of one worker, killed by the master: WORKER:<pid> once it is idle

*/
namespace commands;

class EventloopCommand extends \sys\BaseController {

    public $loop = null;
    public $select = false;
    public $verbose = false;
    public $stopHandler = null;

    public $failed = 0;

    //master: the worker command, workers (pid => [ state, jid, leaving ]), jobs to give, what came back
    public $worker_cmd = '';
    public $workers = [];
    public $queue = [];
    public $stopping = false;
    public $finished = false;
    public $port = 0;
    public $commands = [];
    public $closed = 0;
    public $done = [];
    public $exits = [];
    public $pings = 0;
    public $big = 0;
    public $streamsDone = 0;
    //worker and second master: their Stream on STDOUT
    public $stdout = null;

    //the second master and its worker: its signal, how long the worker took to exit (seconds; false: it did not)
    public $orphan = [ 'pid' => null, 'worker' => null, 'term' => null, 'gone' => null ];

    //worker: a job running, leaving (EXIT written)
    public $busy = false;
    public $leaving = false;

    const JOBS = [ 'j1', 'j2', 'big', 'exit', 'j3', 'crash', 'j4', 'hang' ];
    const DONE = [ 'j1', 'j2', 'big', 'exit', 'j3', 'j4' ];

    public function run() {
	$this->select = !empty(\V::app()->request->params['select']);
	$this->verbose = !empty(\V::app()->request->params['verbose']);
	$this->worker_cmd = 'exec ' . escapeshellarg(PHP_BINARY) . ' -f ' . escapeshellarg(BASE . '/app/v.php') . ' eventloop::run --worker'
	    . ($this->select ? ' --select' : '');
	if (!empty(\V::app()->request->params['worker']))
	    return $this->run_worker();
	if (!empty(\V::app()->request->params['orphan']))
	    return $this->run_orphan();
	return $this->run_master();
    }

    protected function create_loop() {
	if (!$this->select)
	    return \sys\eventloop\EventLoop::create();
	return new \sys\eventloop\EventLoopSelect();
    }

    protected function check($ok, $label) {
	echo ($ok ? 'ok    ' : 'FAIL  ') . $label . "\n";
	if (!$ok)
	    $this->failed++;
    }

    protected function trace($msg) {
	if ($this->verbose)
	    echo sprintf("%8.3f  %s\n", hrtime(true) / 1e9, $msg);
    }

    //-------------------------------------------------------------------
    //master
    public function run_master() {
	$this->loop = $this->create_loop();
	echo "backend: " . get_class($this->loop) . (function_exists('uv_loop_new') ? ' (ext-uv loaded)' : ' (no ext-uv)') . "\n";

	$this->stopHandler = $this->stop_master(...);
	$this->loop->addSignal(SIGINT, $this->stopHandler);
	$this->loop->addSignal(SIGTERM, $this->stopHandler);

	$this->timers();
	$this->signals();
	$this->streams();

	//the listener, as setup_job_listener
	$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
	if (!$server) {
	    $this->check(false, "listen on 127.0.0.1: {$errstr}");
	    exit(1);
	}
	stream_set_blocking($server, false);
	$this->port = (int)parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT);
	$this->loop->addReadStream($server, function($server) {
	    $conn = @stream_socket_accept($server, 0);
	    if (!$conn)
		return;
	    (new \sys\eventloop\Stream($this->loop, $conn))->readLines($this->job_command(...), function() {
		$this->closed++;
	    });
	});

	$this->ensure_workers();
	$this->orphan();

	//the jobs, from a client; the last one without a newline
	$this->loop->addTimer(0.5, function() {
	    //CLD: 2026-12-19T09:55:00Z: as the daemon's protocol, NEWJOB:<id> (bare ids were never dispatched)
	    $this->client(implode("\n", array_map(fn($jid) => "NEWJOB:{$jid}", self::JOBS)));
	});

	$watchdog = $this->loop->addTimer(30, function() {
	    $this->check(false, 'the scenario finished within 30 s');
	    $this->loop->stop();
	});

	$this->loop->run();
	$this->loop->cancelTimer($watchdog);

	//what came back
	$this->check(count($this->commands) == count(self::JOBS) + 1, 'the listener got ' . count($this->commands) . ' commands of ' . (count(self::JOBS) + 1)
	    . ', the one without a newline too');
	$this->check($this->closed == 2, "both connections closed ({$this->closed})");
	$missing = array_diff(self::DONE, $this->done);
	$this->check(!$missing, 'jobs done: ' . implode(', ', $this->done) . ($missing ? '; missing: ' . implode(', ', $missing) : ''));
	$this->check($this->big == 1048576, "the 1 MB line came whole ({$this->big} bytes)");
	$this->check($this->streamsDone == 2, "both stream checks finished ({$this->streamsDone})");
	$this->check($this->pings > 0, "the workers pinged ({$this->pings}), answered with PONG");
	$this->check($this->exited_with('exit', fn($e) => $e['leaving'] && $e['code'] === 0), 'the leaving worker wrote EXIT and exited with 0');
	$this->check($this->exited_with('crash', fn($e) => $e['code'] === 3), 'the crashing worker exited with 3');
	$this->check($this->exited_with('hang', fn($e) => $e['code'] === null && $e['term'] === SIGKILL), 'the hung worker was killed by SIGKILL after SIGTERM');
	$this->check($this->orphan['term'] === SIGKILL, 'a second master, its worker idle, was killed by SIGKILL');
	$this->check(is_float($this->orphan['gone']), 'its worker found the master gone (stdin closed) and exited'
	    . (is_float($this->orphan['gone']) ? sprintf(' in %.1f s', $this->orphan['gone']) : ': not within 3 s'));

	//the daemon's shutdown
	$this->stopping = true;
	$this->loop->removeReadStream($server);
	fclose($server);
	$pids = array_keys($this->workers);
	foreach ($this->workers as $w)
	    $w['process']->kill(SIGTERM);
	$deadline = microtime(true) + 5;
	while (!empty($this->workers) && microtime(true) < $deadline) {
	    $this->loop->addTimer(0.1, function() { $this->loop->stop(); });
	    $this->loop->run();
	}
	$this->check(empty($this->workers), count($pids) . ' workers exited on SIGTERM within 5 s');
	$codes = array_map(fn($e) => $e['code'], array_filter($this->exits, fn($e) => in_array($e['pid'], $pids)));
	$this->check($codes && array_values(array_unique($codes)) === [ 0 ], 'with code 0 (' . implode(', ', array_map('json_encode', $codes)) . ')');
	foreach ($this->workers as $pid => $w)
	    posix_kill($pid, SIGKILL);

	echo $this->failed ? "{$this->failed} failed\n" : "all passed\n";
	if ($this->failed)
	    exit(1);
    }

    //Stream on socket pairs; the checks when each reader is at its end
    protected function streams() {
	//1 MB: more than a socket takes at once
	[ $a, $b ] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
	$writer = new \sys\eventloop\Stream($this->loop, $a);
	$reader = new \sys\eventloop\Stream($this->loop, $b);
	$got = $chunks = 0;
	$closed = false;
	$reader->read(function($chunk) use (&$got, &$chunks) {
	    $got += strlen($chunk);
	    $chunks++;
	}, function() use ($reader, $b, &$got, &$chunks, &$closed) {
	    $this->check($got == 1048576 && $chunks > 1, "a stream read in chunks: {$got} bytes in {$chunks} chunks");
	    $this->check($closed, 'end(): the writer closed once all was sent, onClosed called');
	    $this->check(is_resource($b), 'read in chunks, left open at its end');
	    $reader->close();
	    $this->check(!is_resource($b), 'then closed with close()');
	    $this->streamsDone++;
	});
	$writer->write(str_repeat('y', 1048576));
	$buffered = $writer->buffered();
	$this->check($buffered > 0 && $buffered < 1048576, "write() does not block: {$buffered} bytes buffered");
	$writer->end(function() use (&$closed) {
	    $closed = true;
	});

	[ $c, $d ] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
	$writer = new \sys\eventloop\Stream($this->loop, $c);
	$reader = new \sys\eventloop\Stream($this->loop, $d);
	$writer->write(str_repeat('z', 1048576));
	$writer->close();
	$this->check($writer->buffered() == 0 && !is_resource($c), 'close(): what is buffered dropped, closed at once');
	$got2 = 0;
	$reader->readLines(function($line) use (&$got2) {
	    $got2 += strlen($line);
	}, function() use ($d, &$got2) {
	    $this->check($got2 > 0 && $got2 < 1048576 && !is_resource($d), "its peer got what was sent before ({$got2} bytes) as a last line, closed at its end");
	    $this->streamsDone++;
	});
    }

    protected function timers() {
	$once = 0;
	$ticks = 0;
	$this->loop->addTimer(0.2, function() use (&$once) {
	    $once++;
	});
	$periodic = $this->loop->addPeriodicTimer(0.1, function() use (&$ticks) {
	    $ticks++;
	});
	$this->loop->addTimer(0.55, function() use ($periodic) {
	    $this->loop->cancelTimer($periodic);
	});
	$never = $this->loop->addTimer(0.3, function() {
	    $this->check(false, 'a timer cancelled before it fires does not fire');
	});
	$this->loop->cancelTimer($never);

	$this->loop->addTimer(1, function() use (&$once, &$ticks) {
	    $this->check($once === 1, "a timer fired once ({$once})");
	    $this->check($ticks === 5, "a periodic timer (0.1 s) cancelled at 0.55 s fired 5 times ({$ticks})");
	});
    }

    protected function signals() {
	$h1 = 0;
	$h2 = 0;
	$f1 = function() use (&$h1) { $h1++; };
	$f2 = function() use (&$h2) { $h2++; };
	$this->loop->addSignal(SIGUSR1, $f1);
	$this->loop->addSignal(SIGUSR1, $f2);

	$this->loop->addTimer(0.1, function() {
	    posix_kill(getmypid(), SIGUSR1);
	});
	$this->loop->addTimer(0.3, function() use ($f2) {
	    $this->loop->removeSignal(SIGUSR1, $f2);
	    posix_kill(getmypid(), SIGUSR1);
	});
	//no SIGUSR1 after the last handler is removed: its default action ends the process
	$this->loop->addTimer(0.6, function() use (&$h1, &$h2, $f1) {
	    $this->check($h1 === 2 && $h2 === 1, "two handlers of a signal, one removed: called {$h1} and {$h2} times (2 and 1)");
	    $this->loop->removeSignal(SIGUSR1, $f1);
	});
    }

    //a connection to the listener, as Haraka or a web request; closed once written
    protected function client($data) {
	$c = @stream_socket_client("tcp://127.0.0.1:{$this->port}", $errno, $errstr, 2);
	if (!$c) {
	    $this->check(false, "connect to the listener: {$errstr}");
	    return;
	}
	fwrite($c, $data);
	fclose($c);
    }

    protected function job_command($line) {
	$this->trace("listener: {$line}");
	$this->commands[] = $line;
	[ $cmd, $jid ] = explode(':', $line, 2) + [ 1 => '' ];
	if ($cmd == 'NEWJOB') {
	    $this->queue[] = $jid;
	    $this->dispatch_jobs();
	} elseif ($cmd == 'KILLJOB') {
	    foreach ($this->workers as $pid => $w) {
		if ($w['jid'] == $jid)
		    $this->kill_worker($pid);
	    }
	}
    }

    protected function ensure_workers() {
	while (!$this->stopping && count($this->workers) < 2) {
	    if (!$this->start_worker())
		return;
	}
    }

    protected function start_worker() {
	$p = null;
	$p = new \sys\eventloop\ChildProcess($this->loop, $this->worker_cmd,
	    function($line) use (&$p) {
		$this->worker_message($p->pid, $line);
	    },
	    function($code, $term) use (&$p) {
		$this->worker_exit($p->pid, $code, $term);
	    });
	if (!$p->start()) {
	    $this->check(false, 'start a worker');
	    return false;
	}
	$this->trace("worker {$p->pid}: started");
	$this->workers[$p->pid] = [ 'process' => $p, 'state' => 'START', 'jid' => null, 'leaving' => false ];
	return true;
    }

    protected function kill_worker($pid) {
	$this->trace("worker {$pid}: SIGTERM");
	$this->workers[$pid]['state'] = 'STOP';
	$p = $this->workers[$pid]['process'];
	$p->kill(SIGTERM);
	$this->loop->addTimer(2, function() use ($p, $pid) {
	    if ($p->isRunning()) {
		$this->trace("worker {$pid}: still running, SIGKILL");
		posix_kill($pid, SIGKILL);
	    }
	});
    }

    protected function dispatch_jobs() {
	foreach ($this->workers as $pid => $w) {
	    if (!$this->queue)
		return;
	    if ($w['state'] != 'IDLE')
		continue;
	    $jid = array_shift($this->queue);
	    $this->workers[$pid]['state'] = 'ASSIGNED';
	    $this->workers[$pid]['jid'] = $jid;
	    $w['process']->stdin->write("NEWJOB:{$jid}\n");
	}
    }

    protected function worker_message($pid, $msg) {
	if (empty($this->workers[$pid]))
	    return;
	[ $cmd, $arg ] = explode(':', $msg, 2) + [ 1 => '' ];
	$this->trace("worker {$pid}: " . ($cmd == 'DATA' ? 'DATA: ' . strlen($arg) . ' bytes' : $msg));

	switch ($cmd) {
	    case 'PING':
		$this->pings++;
		$this->workers[$pid]['process']->stdin->write("PONG\n");
		return;
	    case 'IDLE':
		$this->workers[$pid]['state'] = 'IDLE';
		$this->workers[$pid]['jid'] = null;
		$this->dispatch_jobs();
		$this->finish();
		return;
	    case 'BUSY':
		$this->workers[$pid]['state'] = 'BUSY';
		//a job that never returns: killed from a second connection, as the Stop of an execution
		if ($arg == 'hang')
		    $this->loop->addTimer(0.5, function() { $this->client("KILLJOB:hang\n"); });
		return;
	    case 'DATA':
		$this->big = strlen($arg);
		return;
	    case 'EXIT':
		$this->workers[$pid]['leaving'] = true;
		return;
	    case 'DONE':
		$this->done[] = $arg;
		$this->finish();
		return;
	}
    }

    protected function worker_exit($pid, $code, $term) {
	$w = $this->workers[$pid] ?? [ 'jid' => null, 'leaving' => false ];
	unset($this->workers[$pid]);
	$this->trace("worker {$pid}: exited, code " . json_encode($code) . ', signal ' . json_encode($term));
	$this->exits[] = [ 'pid' => $pid, 'jid' => $w['jid'], 'leaving' => $w['leaving'], 'code' => $code, 'term' => $term ];
	if ($this->stopping)
	    return;
	$this->ensure_workers();
	$this->dispatch_jobs();
	$this->finish();
    }

    protected function exited_with($jid, callable $test) {
	foreach ($this->exits as $e) {
	    if ($e['jid'] === $jid && $test($e))
		return true;
	}
	return false;
    }

    //all done, the three workers gone and the others idle: the daemon is stopped as by systemd
    protected function finish() {
	if ($this->finished || array_diff(self::DONE, $this->done) || $this->orphan['gone'] === null)
	    return;
	foreach ([ 'exit', 'crash', 'hang' ] as $jid) {
	    if (!$this->exited_with($jid, fn($e) => true))
		return;
	}
	//CLD: 2026-12-19T09:58:00Z: a replacement worker still starting (before its signal handlers) would die of the SIGTERM
	foreach ($this->workers as $w) {
	    if ($w['state'] != 'IDLE')
		return;
	}
	$this->finished = true;
	$this->loop->addTimer(0.1, function() { posix_kill(getmypid(), SIGTERM); });
    }

    //a second master, killed (as a daemon that crashed) once its worker is idle; the worker should exit by itself
    // (posix_kill 0 finds it until it exited and was reaped by init, its parent once the master is gone)
    protected function orphan() {
	$cmd = 'exec ' . escapeshellarg(PHP_BINARY) . ' -f ' . escapeshellarg(BASE . '/app/v.php') . ' eventloop::run --orphan'
	    . ($this->select ? ' --select' : '');
	$p = null;
	$p = new \sys\eventloop\ChildProcess($this->loop, $cmd,
	    function($line) use (&$p) {
		[ $cmd, $worker ] = explode(':', $line, 2) + [ 1 => '' ];
		if ($cmd != 'WORKER' || $this->orphan['worker'])
		    return;
		$this->orphan['worker'] = (int)$worker;
		$this->trace("orphan master {$p->pid}: its worker {$worker} is idle, SIGKILL to the master");
		$p->kill(SIGKILL);
	    },
	    function($code, $term) use (&$p) {
		$this->orphan['term'] = $term;
		$this->trace("orphan master {$p->pid}: exited, code " . json_encode($code) . ', signal ' . json_encode($term));
		$worker = $this->orphan['worker'];
		if (!$worker) {
		    $this->orphan['gone'] = false;
		    $this->finish();
		    return;
		}
		$since = hrtime(true) / 1e9;
		$this->loop->addPeriodicTimer(0.1, function($timer) use ($worker, $since) {
		    $elapsed = hrtime(true) / 1e9 - $since;
		    $alive = posix_kill($worker, 0);
		    if ($alive && $elapsed < 3)
			return;
		    $this->loop->cancelTimer($timer);
		    if ($alive)
			posix_kill($worker, SIGKILL);
		    $this->orphan['gone'] = $alive ? false : $elapsed;
		    $this->trace("orphan worker {$worker}: " . ($alive ? 'still running after 3 s, SIGKILL' : 'exited'));
		    $this->finish();
		});
	    });
	if (!$p->start()) {
	    $this->check(false, 'start a second master');
	    $this->orphan['gone'] = false;
	}
	$this->orphan['pid'] = $p->pid;
    }

    public function stop_master($signo) {
	$this->trace("master: signal {$signo}, stop");
	$this->loop->removeSignal(SIGINT, $this->stopHandler);
	$this->loop->removeSignal(SIGTERM, $this->stopHandler);
	$this->loop->stop();
    }

    //-------------------------------------------------------------------
    //the second master: one worker, its pid once it is idle, PONG to its PING; waits to be killed
    public function run_orphan() {
	$this->loop = $this->create_loop();
	$this->stdout = new \sys\eventloop\Stream($this->loop, STDOUT);
	$p = null;
	$p = new \sys\eventloop\ChildProcess($this->loop, $this->worker_cmd,
	    function($line) use (&$p) {
		if ($line == 'IDLE')
		    $this->stdout->write("WORKER:{$p->pid}\n");
		elseif ($line == 'PING')
		    $p->stdin->write("PONG\n");
	    },
	    function() {
		$this->loop->stop();
	    });
	if (!$p->start())
	    exit(1);
	$this->loop->run();
    }

    //-------------------------------------------------------------------
    //worker
    public function run_worker() {
	$this->loop = $this->create_loop();

	$this->stopHandler = function($signo) {
	    $this->loop->removeSignal(SIGINT, $this->stopHandler);
	    $this->loop->removeSignal(SIGTERM, $this->stopHandler);
	    $this->loop->stop();
	};
	$this->loop->addSignal(SIGINT, $this->stopHandler);
	$this->loop->addSignal(SIGTERM, $this->stopHandler);

	$this->stdout = new \sys\eventloop\Stream($this->loop, STDOUT);
	(new \sys\eventloop\Stream($this->loop, STDIN))->readLines($this->worker_command(...), function() {
	    $this->loop->stop();
	});
	$this->loop->addPeriodicTimer(0.5, function() {
	    if (!$this->busy && !$this->leaving)
		$this->stdout->write("PING\n");
	});

	$this->stdout->write("IDLE\n");
	$this->loop->run();
    }

    protected function worker_command($line) {
	[ $cmd, $jid ] = explode(':', $line, 2) + [ 1 => '' ];
	if ($cmd != 'NEWJOB')
	    return;

	$this->busy = true;
	$this->stdout->write("BUSY:{$jid}\n");
	switch ($jid) {
	    //as a job that blocks: no loop, SIGTERM only noted
	    case 'hang':
		$this->loop->addTimer(0, function() {
		    while (true)
			sleep(30);
		});
		return;
	    case 'crash':
		$this->loop->addTimer(0.1, function() { exit(3); });
		return;
	    case 'big':
		//over the pipe's 64 KB: written as the master reads
		$this->stdout->write('DATA:' . str_repeat('x', 1048576) . "\n");
		break;
	}
	$this->loop->addTimer(0.2, function() use ($jid) {
	    $this->busy = false;
	    //as the daemon's worker over its memory limit: EXIT before DONE, then its stdout ends
	    if ($jid == 'exit') {
		$this->leaving = true;
		$this->stdout->write("EXIT\n");
		$this->stdout->write("DONE:{$jid}\n");
		$this->stdout->end(function() { $this->loop->stop(); });
		return;
	    }
	    $this->stdout->write("DONE:{$jid}\n");
	    $this->stdout->write("IDLE\n");
	});
    }
}
