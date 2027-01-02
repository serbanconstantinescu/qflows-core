<?php

//CLD: 2027-01-02T17:00:00+02:00: one small server on 127.0.0.1 for the check suite's `hosts` checks (commands/CheckCommand::suiteHosts): what each client sends when it
//connects, one line of JSON a connection on stdout; not for any other use.
//  php HostTestServer.php imap|ftp|first      prints `PORT <n>`, then serves one connection at a time until it is stopped (or after 2 minutes)
//	imap: a sign-in and one folder; ftp: a folder of one file, its PASV answer names another address (10.255.255.1); first: the first bytes received, then closed

$mode = $argv[1] ?? 'first';
$server = stream_socket_server('tcp://127.0.0.1:0');
$port = fn($s) => (int)substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
echo 'PORT ' . $port($server) . "\n";
$end = time() + 120;
while (time() < $end) {
    $c = @stream_socket_accept($server, 5);
    if (!$c)
	continue;
    stream_set_timeout($c, 5);
    $got = [];
    if ($mode === 'first') {
	$got[] = base64_encode((string)fread($c, 2000));
    } elseif ($mode === 'imap') {
	fwrite($c, "* OK [CAPABILITY IMAP4rev1] ready\r\n");
	while (($line = fgets($c)) !== false) {
	    $got[] = trim($line);
	    [ $tag, $cmd ] = explode(' ', trim($line)) + [ '', '' ];
	    fwrite($c, (strtoupper($cmd) === 'LIST' ? "* LIST () \"/\" INBOX\r\n" : '') . "{$tag} OK done\r\n");
	}
    } else {
	$data = null;
	fwrite($c, "220 ready\r\n");
	while (($line = fgets($c)) !== false) {
	    $got[] = $line = trim($line);
	    $cmd = strtoupper(strtok($line, ' '));
	    if ($cmd === 'PASV') {
		$data = stream_socket_server('tcp://127.0.0.1:0');
		fwrite($c, '227 Entering Passive Mode (10,255,255,1,' . intdiv($port($data), 256) . ',' . $port($data) % 256 . ")\r\n");
	    } elseif ($cmd === 'MLSD') {
		$d = $data ? @stream_socket_accept($data, 5) : null;
		fwrite($c, "150 listing\r\n");
		if ($d) {
		    fwrite($d, "type=file;size=4;modify=20261020074703; a.csv\r\n");
		    fclose($d);
		}
		fwrite($c, "226 done\r\n");
	    } else {
		fwrite($c, match($cmd) { 'USER' => "331 password\r\n", 'PASS' => "230 in\r\n", 'PWD' => "257 \"/\" here\r\n", 'TYPE', 'CWD' => "200 ok\r\n", 'QUIT' => "221 bye\r\n", default => "500 unknown\r\n" });
		if ($cmd === 'QUIT')
		    break;
	    }
	}
    }
    fclose($c);
    echo json_encode($got) . "\n";
}
