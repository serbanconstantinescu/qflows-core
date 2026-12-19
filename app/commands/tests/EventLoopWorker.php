<?php

//the processes of the check suite's `eventloop` checks (commands/tests/EventLoopCheck.php); not for any other use. Only sys\eventloop is loaded (not the app).
//  php EventLoopWorker.php worker [--select]   a worker: the daemon's protocol over stdin/stdout (IDLE, NEWJOB:<id>, BUSY:<id>, DONE:<id>, PING/PONG, EXIT);
//                                              jobs: hang (never returns), crash (exit code 3), big (a 1 MB line), exit (EXIT, then its stdout ends), others 0.2 s
//  php EventLoopWorker.php orphan [--select]   a master of one worker, to be killed: WORKER:<pid> once the worker is idle, PONG to its PING
//  --select: EventLoopSelect even when ext-uv is there

foreach([ 'EventLoop', 'EventLoopUv', 'EventLoopSelect', 'Stream', 'ChildProcess' ] as $__c)
    require_once dirname(__DIR__, 2) . "/sys/eventloop/{$__c}.php";

class EventLoopWorker {

    public $loop = null;
    public $select = false;
    public $stopHandler = null;
    //its Stream on STDOUT
    public $stdout = null;

    //worker: a job running, leaving (EXIT written)
    public $busy = false;
    public $leaving = false;

    public static function command($mode, $select) {
	return 'exec ' . escapeshellarg(PHP_BINARY) . ' -f ' . escapeshellarg(__FILE__) . " {$mode}" . ($select ? ' --select' : '');
    }

    //the second master: one worker, its pid once it is idle, PONG to its PING; waits to be killed
    public function run_orphan() {
	$this->loop = $this->select ? new \sys\eventloop\EventLoopSelect() : \sys\eventloop\EventLoop::create();
	$this->stdout = new \sys\eventloop\Stream($this->loop, STDOUT);
	$p = null;
	$p = new \sys\eventloop\ChildProcess($this->loop, self::command('worker', $this->select),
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
	$this->loop = $this->select ? new \sys\eventloop\EventLoopSelect() : \sys\eventloop\EventLoop::create();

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

$__w = new EventLoopWorker();
$__w->select = in_array('--select', $argv, true);
match($argv[1] ?? '') {
    'worker' => $__w->run_worker(),
    'orphan' => $__w->run_orphan(),
    default => exit(1),
};
