<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Support;

/** Ordinary disposable users follow AdminWebSession's native login form, cookies and CSRF token path. */
trait UserWebSession {
	/**
	 * @return list<string> Real session headers; never Basic authentication or an OCS/CSRF bypass.
	 * @param string $uid Native session user ID; never an administrative identity supplied by a client.
	 * @param string $password Disposable native login password, never persisted or included in assertion messages.
	 */
	protected function userSession(string $uid, string $password): array {
		$browser = curl_init();
		curl_setopt_array($browser, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
			CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEFILE => '']);
		try {
			$login = $this->browse($browser, 'GET', '/index.php/login');
			self::assertSame(200, $login['status']);
			self::assertSame(1, preg_match('/data-requesttoken="([^"]+)"/', $login['body'], $token));
			$login = $this->browse($browser, 'POST', '/index.php/login', ['user' => $uid, 'password' => $password,
				'requesttoken' => html_entity_decode($token[1], ENT_QUOTES)]);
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
			return ['Cookie: ' . implode('; ', $cookies),
				'requesttoken: ' . json_decode($current['body'], true, 512, JSON_THROW_ON_ERROR)['token']];
		} finally {
			unset($browser);
		}
	}
}
