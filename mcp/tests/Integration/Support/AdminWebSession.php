<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Support;

/** The existing native admin web login, shared without Basic authentication or a CSRF bypass. */
trait AdminWebSession {
	/** @return list<string> A real web login and its current CSRF token, without Basic or OCS bypass. */
	private function adminSession(): array {
		$browser = curl_init();
		curl_setopt_array($browser, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
			CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEFILE => '']);
		try {
			$login = $this->browse($browser, 'GET', '/index.php/login');
			self::assertSame(200, $login['status']);
			self::assertSame(1, preg_match('/data-requesttoken="([^"]+)"/', $login['body'], $token));
			$login = $this->browse($browser, 'POST', '/index.php/login', ['user' => 'admin',
				'password' => getenv('NEXTCLOUD_ADMIN_PASSWORD'), 'requesttoken' => html_entity_decode($token[1], ENT_QUOTES)]);
			self::assertSame(303, $login['status']);
			self::assertSame(1, preg_match('/^Location: (.+)$/mi', $login['headers'], $location));
			self::assertStringNotContainsString('/login', $location[1]);
			$current = $this->browse($browser, 'GET', '/index.php/csrftoken');
			self::assertSame(200, $current['status']);
			$cookies = [];
			foreach (curl_getinfo($browser, CURLINFO_COOKIELIST) as $cookie) {
				$parts = explode("\t", $cookie);
				$cookies[] = $parts[5] . '=' . $parts[6];
			}
			return ['Cookie: ' . implode('; ', $cookies), 'requesttoken: ' . json_decode($current['body'], true)['token']];
		} finally {
			unset($browser);
		}
	}

	/**
	 * @param \CurlHandle $browser In-memory cookie jar, following the existing ConsentHttpTest login path.
	 * @param string $method HTTP verb.
	 * @param string $path Core login/token route.
	 * @param array<string, mixed>|null $form Login form or no body.
	 * @return array{status:int, headers:string, body:string} Login response, never persisted with credentials.
	 */
	private function browse(\CurlHandle $browser, string $method, string $path, ?array $form = null): array {
		curl_setopt_array($browser, [CURLOPT_URL => Http::BASE . $path, CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_POSTFIELDS => $form === null ? null : http_build_query($form),
			CURLOPT_HTTPHEADER => $form === null ? ['Accept: text/html'] : ['Accept: text/html',
				'Origin: http://localhost', 'Content-Type: application/x-www-form-urlencoded']]);
		$raw = curl_exec($browser);
		self::assertIsString($raw);
		$size = (int)curl_getinfo($browser, CURLINFO_HEADER_SIZE);
		return ['status' => (int)curl_getinfo($browser, CURLINFO_RESPONSE_CODE),
			'headers' => substr($raw, 0, $size), 'body' => substr($raw, $size)];
	}

}
