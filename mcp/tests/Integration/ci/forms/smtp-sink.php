<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/** A test-only sink restricted to a synthetic mailbox. It has no delivery path. */
$server = stream_socket_server('0.0.0.0:2525');
if ($server === false) {
	exit(1);
}
while (($client = stream_socket_accept($server, -1)) !== false) {
	stream_set_timeout($client, 10);
	fwrite($client, "220 local Forms test capture\r\n");
	$accept = false;
	while (($line = fgets($client, 8192)) !== false) {
		$command = strtoupper(strtok($line, " \r\n") ?: '');
		if ($command === 'QUIT') {
			fwrite($client, "221 closing\r\n");
			break;
		}
		if ($command === 'RCPT') {
			$accept = preg_match('/^RCPT TO:<receipt@example\.test>\s*$/i', trim($line)) === 1;
			fwrite($client, $accept ? "250 accepted\r\n" : "550 synthetic address only\r\n");
			continue;
		}
		if ($command === 'DATA' && $accept) {
			fwrite($client, "354 end with dot\r\n");
			$message = '';
			while (($data = fgets($client, 8192)) !== false && rtrim($data, "\r\n") !== '.') {
				$message .= $data;
				if (strlen($message) > 65536) {
					break 2;
				}
			}
			file_put_contents('/capture/fm48c-mail.log', $message, FILE_APPEND | LOCK_EX);
			$accept = false;
			fwrite($client, "250 captured locally\r\n");
			continue;
		}
		fwrite($client, $command === 'DATA' ? "554 no synthetic recipient\r\n" : "250 local fixture\r\n");
	}
	fclose($client);
}
