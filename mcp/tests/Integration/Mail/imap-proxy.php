<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

use OCA\Mcp\Tests\Integration\Mail\ImapProbe;

/*
 * A loopback TCP proxy to the throwaway IMAP server of a Mail cell, started by ImapProxy: it logs each connection and
 * each UID STORE, and can lose the connection at one of them, after the server answered and before the client hears it.
 * It can answer NO to a UID FETCH in place of the server, with the connection and the selection alive.
 * It can change a message as another client, on a connection of its own, right before the server gets one UID FETCH.
 * It can also turn the READ-WRITE of an opened folder into READ-ONLY, as a server does for a folder shared without write access.
 *
 * Usage: php imap-proxy.php <port> <imap host> <imap port> <log file> <number of the UID STORE to cut at, 0 for none> <STORE or FETCH: the command counted to cut> <1 for read-only folders> <numbers of the UID FETCH to refuse, comma-separated> <JSON of the change before a UID FETCH: its number, folder, UID and STORE item; [] for none>
 */
[, $port, $host, $imapPort, $log, $cutAt, $cutOn, $readOnly, $refuse, $change] = $argv;
require __DIR__ . '/ImapProbe.php';
$omitCopyUid = ($argv[10] ?? '0') === '1';
$omitAppendUid = ($argv[11] ?? '0') === '1';
[$changeAt, $folder, $uid, $item] = json_decode($change, true, 512, JSON_THROW_ON_ERROR) ?: [0, '', '', ''];
$write = static fn (string $line) => file_put_contents($log, $line . "\n", FILE_APPEND);
$server = stream_socket_server("tcp://127.0.0.1:$port", $errno, $error) ?: throw new RuntimeException($error);
$write('ready');
$peers = [];
$sockets = [];
$counted = 0;
$fetches = 0;
$refused = array_filter(explode(',', $refuse));
$drop = static function (int $id) use (&$peers, &$sockets): void {
	foreach ([$id, $peers[$id]] as $end) {
		fclose($sockets[$end]);
		unset($sockets[$end], $peers[$end]);
	}
};
while (true) {
	$ready = [$server, ...array_values($sockets)];
	$none = null;
	if (stream_select($ready, $none, $none, 60) === false) {
		exit(1);
	}
	foreach ($ready as $socket) {
		if ($socket === $server) {
			$client = stream_socket_accept($server);
			$upstream = stream_socket_client("tcp://$host:$imapPort");
			$sockets[(int)$client] = $client;
			$sockets[(int)$upstream] = $upstream;
			$peers[(int)$client] = (int)$upstream;
			$peers[(int)$upstream] = (int)$client;
			$fromClient[(int)$client] = true;
			$write('connect');
			continue;
		}
		$id = (int)$socket;
		if (!isset($sockets[$id])) {
			continue;
		}
		$data = fread($socket, 65536);
		if ($data === '' || $data === false) {
			$drop($id);
			continue;
		}
		if ($omitCopyUid && !isset($fromClient[$id])) {
			$data = preg_replace('/\[COPYUID [^\]]+\]/i', '', $data, -1, $removed);
			if ($removed > 0) {
				$write('copyuid_omitted');
			}
		}
		if ($omitAppendUid && !isset($fromClient[$id])) {
			$data = preg_replace('/\[APPENDUID [^\]]+\]/i', '', $data, -1, $removed);
			if ($removed > 0) {
				$write('appenduid_omitted');
			}
		}
		if (isset($fromClient[$id]) && preg_match('/^\S+ APPEND /mi', $data) === 1) {
			$write('append');
		}
		if ($readOnly === '1' && !isset($fromClient[$id])) {
			$data = str_replace('[READ-WRITE]', '[READ-ONLY]', $data);
		}
		if (isset($fromClient[$id]) && preg_match('/^(\S+) UID FETCH /m', $data, $command) === 1) {
			$fetches++;
			if ($fetches === $changeAt) {
				$other = new ImapProbe($host, (int)$imapPort, 'alice', (string)getenv('MCP_IT_IMAP_PASSWORD'));
				$other->store($folder, (string)$uid, $item);
				$other->close();
				$write('changed');
			}
			if (in_array((string)$fetches, $refused, true)) {
				$write('refused');
				fwrite($socket, $command[1] . " NO [UNAVAILABLE] Not now\r\n");
				continue;
			}
		}
		fwrite($sockets[$peers[$id]], $data);
		if (isset($fromClient[$id]) && preg_match('/^\S+ UID (STORE|MOVE|COPY) /m', $data, $effect) === 1) {
			$write(strtolower($effect[1]));
		}
		if (isset($fromClient[$id]) && preg_match('/^\S+ UID FETCH .*\b(?:BODY|BINARY)\.PEEK\[/mi', $data) === 1) {
			$write('peek');
		}
		if (isset($fromClient[$id]) && preg_match("/^\\S+ UID $cutOn /m", $data) === 1) {
			if (++$counted === (int)$cutAt) {
				// The server has done it once it answers; the client never hears that.
				fread($sockets[$peers[$id]], 65536);
				$write('cut');
				$drop($id);
			}
		}
	}
}
