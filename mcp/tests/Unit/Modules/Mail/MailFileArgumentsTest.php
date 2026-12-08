<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Mail\Attaching\MailFileArguments;
use PHPUnit\Framework\TestCase;

/** Invalid attachment paths identify the declared attachments field, never a generic path argument. */
final class MailFileArgumentsTest extends TestCase {
	/** @return void PathGuard failures retain the tool's own field. */
	public function testTraversalReportsTheAttachmentsField(): void {
		try { MailFileArguments::paths(['attachments' => ['/../proof.pdf']]); self::fail('Traversal accepted'); }
		catch (ArgumentValidationException $error) { self::assertSame('attachments', $error->details()['field']); }
	}
}
