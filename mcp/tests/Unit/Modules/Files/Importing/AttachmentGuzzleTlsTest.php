<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Importing;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use OCP\Http\Client\IResponse;

/** Exercises the real Guzzle cURL transport at the version bundled by Nextcloud 34 and 35. */
final class AttachmentGuzzleTlsTest extends AttachmentTlsTestCase {
	protected function request(string $url, array $options): IResponse {
		(new Client(['handler' => HandlerStack::create(new CurlHandler())]))->get($url, $options);
		return $this->createStub(IResponse::class);
	}
}
