<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Contract\NextcloudApi;

use OCA\Mcp\Modules\Mail\Attaching\MailDraftFileSupport;
use PHPUnit\Framework\TestCase;

/** The minimum follows native draft attachment retention, independently of the older copy service. */
final class MailDraftFilesContractTest extends TestCase {
	/** @return void The first fixed source retaining handled attachments is the runtime minimum. */
	public function testNativeDraftRetentionDeterminesTheMinimum(): void {
		$releases = json_decode((string)file_get_contents(__DIR__ . '/../../../fixtures/nextcloud-api/mail-draft-files.json'), true, 512, JSON_THROW_ON_ERROR);
		$first = null;
		foreach ($releases as $version => $release) {
			self::assertSame('https://raw.githubusercontent.com/nextcloud/mail/v' . $version . '/lib/Service/MailTransmission.php', $release['url']);
			self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $release['sha256']);
			self::assertIsInt($release['line'] ?? null, 'Run generate-mail-draft-files.php');
			self::assertIsBool($release['attachmentsKept'] ?? null);
			self::assertSame($release['attachmentsKept'], MailDraftFileSupport::kept($version), $version);
			if ($release['attachmentsKept']) { $first ??= $version; }
		}
		self::assertSame('5.12.5', $first);
		self::assertSame($first, MailDraftFileSupport::MINIMUM_VERSION);
		foreach (['', 'unknown', 'dev-main', '6', '9.0'] as $unknown) { self::assertFalse(MailDraftFileSupport::kept($unknown)); }
	}
}
