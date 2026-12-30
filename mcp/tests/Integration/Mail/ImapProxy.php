<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Mail;

use OCP\IDBConnection;
use OCP\Server;
use RuntimeException;

/** Puts imap-proxy.php between one Mail account of the cell and its server, to count connections, to lose one, to refuse a FETCH or to open its folders read-only. */
final class ImapProxy {
	private const PORT = 31993;

	/** @var resource the proxy process */
	private $process;
	private string $log;
	/** @var array{inbound_host:string, inbound_port:int|string} the server of the account */
	private array $server;

	/** @param int $account Mail account @param int $cutAt number of the UID STORE to lose the connection at, 0 for none @param string $cutOn STORE, or FETCH to count those instead @param bool $readOnly whether the server seems to open every folder only for reading @param list<int> $refuse numbers of the UID FETCH the server seems to refuse @param array{}|array{int, string, int, string} $change number of the UID FETCH right before which another client changes a message of alice, with its folder, UID and STORE item @param bool $omitCopyUid Whether to suppress COPYUID in test responses. @param bool $omitAppendUid Whether to suppress APPENDUID in test responses. */
	public function __construct(private int $account, int $cutAt = 0, string $cutOn = 'STORE', bool $readOnly = false, array $refuse = [], array $change = [], bool $omitCopyUid = false, bool $omitAppendUid = false) {
		$this->log = (string)tempnam(sys_get_temp_dir(), 'imap-proxy');
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$result = $query->select('inbound_host', 'inbound_port')->from('mail_accounts')->where($query->expr()->eq('id', $query->createNamedParameter($account)))->executeQuery();
		$this->server = $result->fetch();
		$result->closeCursor();
		$process = proc_open([PHP_BINARY, __DIR__ . '/imap-proxy.php', (string)self::PORT, $this->server['inbound_host'], (string)$this->server['inbound_port'], $this->log, (string)$cutAt, $cutOn, $readOnly ? '1' : '0', implode(',', $refuse), json_encode($change, JSON_THROW_ON_ERROR), $omitCopyUid ? '1' : '0', $omitAppendUid ? '1' : '0'],
			[['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', $this->log . '.err', 'w']], $pipes);
		$this->process = $process ?: throw new RuntimeException('Cannot start the IMAP proxy');
		for ($i = 0; $i < 100 && $this->count('ready') === 0; $i++) {
			usleep(50_000);
		}
		if ($this->count('ready') === 0) {
			throw new RuntimeException('The IMAP proxy did not start: ' . file_get_contents($this->log . '.err'));
		}
		$this->point('127.0.0.1', self::PORT);
	}

	/** @param string $event connect, store, refused, changed or cut @return int how often it happened */
	public function count(string $event): int {
		return count(array_keys(file($this->log, FILE_IGNORE_NEW_LINES) ?: [], $event, true));
	}

	/** @return void the account goes back to its server and the proxy ends */
	public function close(): void {
		$this->point($this->server['inbound_host'], (int)$this->server['inbound_port']);
		proc_terminate($this->process, 9);
		proc_close($this->process);
		@unlink($this->log);
		@unlink($this->log . '.err');
	}

	private function point(string $host, int $port): void {
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->update('mail_accounts')->set('inbound_host', $query->createNamedParameter($host))->set('inbound_port', $query->createNamedParameter($port))
			->where($query->expr()->eq('id', $query->createNamedParameter($this->account)))->executeStatement();
	}
}
