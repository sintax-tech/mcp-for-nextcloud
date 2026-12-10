<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Files;

use OCA\Mcp\Tests\Unit\Modules\Files\Importing\AttachmentTlsTestCase;
use OCP\Http\Client\{IClientService, IResponse};
use OCP\Server;

require_once dirname(__DIR__, 2) . '/Unit/Modules/Files/Importing/AttachmentTlsOrigin.php';
require_once dirname(__DIR__, 2) . '/Unit/Modules/Files/Importing/AttachmentTlsTestCase.php';

/** Exercises the actual Nextcloud HTTP client service and its bundled Guzzle middleware. */
final class AttachmentNextcloudTlsTest extends AttachmentTlsTestCase {
	protected function request(string $url, array $options): IResponse {
		return Server::get(IClientService::class)->newClient()->get($url, $options);
	}
}
