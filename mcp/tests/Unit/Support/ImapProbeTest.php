<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Support;

use OCA\Mcp\Tests\Integration\Mail\ImapProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

/** Exercise the actual read-only IMAP probe with protocol octets over a local socket pair, without a server. */
final class ImapProbeTest extends TestCase {
	/** @return iterable<string,array{string,string}> Literal bytes and optional FETCH attributes after the literal. */
	public static function literals(): iterable {
		$headers = "Subject: synthetic reply\r\nContent-Type: text/plain\r\n\r\n";
		yield 'body without final CRLF' => [$headers . 'Q3 native OAuth reply', ''];
		yield 'body with final CRLF' => [$headers . "Q3 native OAuth reply\r\n", ''];
		yield 'binary and tag-like body lines' => [$headers . "\0binary\r\np2 OK this is message data\r\nlast", ''];
		yield 'attributes after literal' => [$headers . 'body', ' FLAGS (\\Seen)'];
		yield 'empty literal' => ['', ''];
	}

	/** @param string $message Literal octets. @param string $attributes FETCH tail. @return void Preserve every byte and only issue read-only commands. */
	#[DataProvider('literals')]
	public function testRawReadsTheAdvertisedLiteralInsteadOfDiscardingItsLastLine(string $message, string $attributes): void {
		$response = 'p1 OK examined' . "\r\n* 1 FETCH (UID 7 BODY[] {" . strlen($message) . "}\r\n"
			. $message . $attributes . ")\r\np2 OK fetched\r\np3 OK closed\r\n";
		[$raw, $commands] = $this->read($response);
		self::assertSame($message, $raw);
		self::assertSame("p1 EXAMINE \"Sent\"\r\np2 UID FETCH 7 (BODY.PEEK[])\r\np3 CLOSE\r\n", $commands);
	}

	/** @return void A successful FETCH without a matching message still returns no content. */
	public function testMissingUidReturnsAnEmptyString(): void {
		self::assertSame('', $this->read("p1 OK examined\r\np2 OK fetched\r\np3 OK closed\r\n")[0]);
	}

	/** @return void A closed stream before the advertised octet count never returns a partial message. */
	public function testTruncatedLiteralFailsClosed(): void {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('IMAP literal ended before its advertised length');
		$this->read("p1 OK examined\r\n* 1 FETCH (UID 7 BODY[] {64}\r\nshort");
	}

	/** @param string $response Preloaded server-side bytes, then EOF. @return array{string,string} Actual raw result and commands written by the probe. */
	private function read(string $response): array {
		$sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		self::assertIsArray($sockets);
		[$client, $server] = $sockets;
		try {
			self::assertSame(strlen($response), fwrite($server, $response));
			stream_socket_shutdown($server, STREAM_SHUT_WR);
			$reflection = new ReflectionClass(ImapProbe::class);
			$probe = $reflection->newInstanceWithoutConstructor();
			$reflection->getProperty('socket')->setValue($probe, $client);
			$raw = $probe->raw('Sent', 7);
			stream_set_blocking($server, false);
			return [$raw, (string)stream_get_contents($server)];
		} finally {
			fclose($client);
			fclose($server);
		}
	}
}
