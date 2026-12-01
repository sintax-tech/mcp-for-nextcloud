<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Calendar;
use PHPUnit\Framework\TestCase;
/** The verified loader preserves strict_types without emitting bytes before the renamed declaration. */
final class PinnedTipBrokersTest extends TestCase {
	/** @return void The same source and hash load on every supported PHP, without a close/reopen prefix. */
	public function testStrictDeclarationLoadsWithoutOutput(): void {
		$source = "<?php\ndeclare(strict_types=1);\nnamespace OCA\\DAV\\CalDAV;\nfinal class StrictLoaderProof {}";
		ob_start();
		try { PinnedTipBrokers::declare('StrictProof', $source, hash('sha256', $source)); }
		finally { $output = ob_get_clean(); }
		self::assertSame('', $output);
		self::assertTrue(class_exists('OCA\\Mcp\\Tests\\Pinned\\NcStrictProof\\CalDAV\\StrictLoaderProof', false));
	}
	/** @return void Bad bytes remain refused before evaluating any declaration. */
	public function testChangedSourceIsRejected(): void {
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('differs from its pin');
		PinnedTipBrokers::declare('Invalid', '<?php echo "must not run";', str_repeat('0', 64));
	}
}
