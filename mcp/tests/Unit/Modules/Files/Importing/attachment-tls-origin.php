<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

use OCA\Mcp\Tests\Unit\Modules\Files\Importing\AttachmentTlsOrigin;

require_once __DIR__ . '/AttachmentTlsOrigin.php';

$context = stream_context_create(['ssl' => [
	'local_cert' => $argv[1],
	'local_pk' => $argv[2],
]]);
$server = stream_socket_server('tls://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if ($server === false) {
	throw new RuntimeException($error, $errno);
}
fwrite(STDOUT, substr(strrchr(stream_socket_get_name($server, false), ':'), 1) . "\n");
$connection = stream_socket_accept($server, 5);
if ($connection === false) {
	exit(1);
}
stream_set_timeout($connection, 5);
while (($line = fgets($connection)) !== false && trim($line) !== '') {
	// Wait for the end of the request headers.
}

$bytes = AttachmentTlsOrigin::BYTES;
$limit = AttachmentTlsOrigin::LIMIT;
$gzip = gzencode($bytes);
$headers = match ($argv[3]) {
	'oversized-header' => '200 OK' . "\r\nContent-Length: " . ($limit + 1),
	'oversized-stream' => "200 OK\r\nTransfer-Encoding: chunked",
	'truncated' => '200 OK' . "\r\nContent-Length: " . (strlen($bytes) + 1),
	'redirect' => "302 Found\r\nLocation: /other\r\nContent-Length: 0",
	'compressed' => "200 OK\r\nContent-Encoding: gzip\r\nContent-Length: " . strlen($gzip),
	default => '200 OK' . "\r\nContent-Length: " . strlen($bytes),
};
fwrite($connection, "HTTP/1.1 $headers\r\nConnection: close\r\n\r\n");
switch ($argv[3]) {
	case 'oversized-stream':
		fwrite($connection, dechex($limit) . "\r\n" . str_repeat('a', $limit) . "\r\n");
		usleep(100000); // Deliver the fitting chunk before writing the one that crosses the limit.
		@fwrite($connection, "1\r\nb\r\n0\r\n\r\n");
		break;
	case 'timeout':
		sleep(2); // The test transport uses a 500ms request budget.
		break;
	case 'redirect':
		break;
	default:
		@fwrite($connection, $argv[3] === 'compressed' ? $gzip : $bytes);
}
fclose($connection);
fclose($server);
