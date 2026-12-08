<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use PHPUnit\Framework\TestCase;

/** The copy dispatcher follows the two required native signatures, never guessing by a version number. */
final class MailAttachmentCopyShapeTest extends TestCase {
	/** @return void Officially generated and hash-verified Mail surfaces retain the exact dispatch signatures. */
	public function testPinnedCopySignatures(): void {
		foreach (['34' => [], '35' => ['contentId', 'disposition']] as $major => $tail) {
			$fixture = require dirname(__DIR__, 3) . '/fixtures/nextcloud-api/' . $major . '.php';
			self::assertSame(['userId', 'name', 'mime', 'fileContents', ...$tail],
				$fixture['classes']['OCA\\Mail\\Service\\Attachment\\AttachmentService']['methods']['addFileFromString']);
		}
	}
}
