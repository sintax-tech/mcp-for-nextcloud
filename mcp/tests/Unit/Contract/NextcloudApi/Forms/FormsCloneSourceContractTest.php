<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\NextcloudApi\Forms;

use OCA\Mcp\Modules\Forms\FormsVersionProfiles;
use PHPUnit\Framework\TestCase;

/** Keeps the runtime clone profile tied to the analyzed Forms release archives. */
final class FormsCloneSourceContractTest extends TestCase {
	public function testCloneProfileIsTiedToThePinnedNativeMethods(): void {
		$directory = __DIR__ . '/../../../../fixtures/nextcloud-api/forms/';
		$pins = json_decode(file_get_contents($directory . 'fm-48b.json'), true, flags: JSON_THROW_ON_ERROR);
		$evidence = json_decode(file_get_contents($directory . 'fm-48d.json'), true, flags: JSON_THROW_ON_ERROR);
		foreach ($evidence as $version => $entry) {
			self::assertSame($pins[$version]['archiveSha256'], $entry['archiveSha256']);
			foreach ($entry['sources'] as $source) {
				self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $source['sha256']);
			}
			$api = $entry['sources']['Controller/ApiController']['methods'];
			self::assertSame('public function newForm(?int $fromId = null): DataResponse', $api['newForm'][0]);
			self::assertSame($pins[$version]['sources']['Controller/ApiController']['methods']['newQuestion'][0], $api['newQuestion'][0]);
			self::assertTrue($api['cloneFacts']['copiesEmailRecipient']);
			self::assertTrue($api['cloneFacts']['createsForActor']);
		}
		self::assertFalse($evidence['5.4.6']['sources']['Controller/ApiController']['methods']['cloneFacts']['resetsOpening']);
		self::assertTrue($evidence['5.5.2']['sources']['Controller/ApiController']['methods']['cloneFacts']['resetsOpening']);
		$enabled = array_values(array_filter(array_keys(FormsVersionProfiles::PROFILES), FormsVersionProfiles::supportsCloning(...)));
		self::assertSame(['5.5.2'], $enabled);
		self::assertFalse(FormsVersionProfiles::supportsCloning('5.5.3'));
	}
}
