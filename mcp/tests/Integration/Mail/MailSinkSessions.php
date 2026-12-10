<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Mail;

/**
 * What the send tests read of the throwaway SMTP sink of a Mail cell (ci/mail/smtp-sink.php), which runs inside the
 * Nextcloud container the tests run in and logs one JSON line per SMTP session it received.
 */
trait MailSinkSessions {
	/**
	 * Every session the sink recorded so far, in log order.
	 *
	 * @return list<array{at:float, ehlo:string|null, from:string|null, rcpt:list<array{address:string, reply:int}>, data:bool, message:string|null, answered:bool|null, commands:list<string>}> the sessions
	 */
	private function sinkSessions(): array {
		$log = '/tmp/mcp-it-smtp-sink.jsonl';
		$stream = @fopen($log, 'rb');
		if ($stream === false) {
			return [];
		}
		try {
			if (!flock($stream, LOCK_SH)) {
				throw new \RuntimeException('Could not lock the SMTP session log.');
			}
			$sessions = [];
			while (($line = fgets($stream)) !== false) {
				if (trim($line) !== '') {
					$sessions[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
				}
			}
			return $sessions;
		} finally {
			fclose($stream);
		}
	}

	/**
	 * The sessions the sink received after a count taken earlier, waiting briefly for the sink to write the last one.
	 *
	 * @param int $before number of sessions before
	 * @param int $expected number of new sessions expected
	 * @param float|null $since ignore earlier connections whose workers appended their logs late
	 * @return list<array<string, mixed>> the new sessions
	 */
	private function newSinkSessions(int $before, int $expected, ?float $since = null): array {
		for ($try = 0;; $try++) {
			$new = array_slice($this->sinkSessions(), $before);
			if ($since !== null) {
				$new = array_values(array_filter($new, static fn (array $session): bool => $session['at'] >= $since));
			}
			if (count($new) >= $expected || $try === 50) {
				return $new;
			}
			usleep(100_000);
		}
	}
}
