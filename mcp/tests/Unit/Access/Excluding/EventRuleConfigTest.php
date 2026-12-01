<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use OCA\Mcp\Access\Excluding\Events\{EventRuleConfig, EventRuleDocument};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Match the official EX-1 configuration type/flags while validating before any write. */
final class EventRuleConfigTest extends TestCase {
	/** @return void Genuine absence is read without a misleading empty string and without seeding a document. */
	public function testAbsenceIsPreservedWithoutWriting(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects(self::once())->method('clearCache')->with(false);
		$config->expects(self::once())->method('hasKey')->with('mcp', 'excluded_calendar_objects', null)->willReturn(false);
		$config->expects(self::never())->method('getValueString');
		$config->expects(self::never())->method('setValueString');
		self::assertNull((new EventRuleConfig($config, new EventRuleDocument()))->read());
	}

	/** @return void Present empty policy retains exact bytes, including the same true flag as collection exclusions. */
	public function testPresentDocumentUsesTheOfficialStringFlags(): void {
		$raw = '{"v":1,"rules":[],"admissionRefs":[]}';
		$config = $this->createMock(IAppConfig::class);
		$config->expects(self::once())->method('clearCache')->with(false);
		$config->expects(self::once())->method('hasKey')->with('mcp', 'excluded_calendar_objects', null)->willReturn(true);
		$config->expects(self::once())->method('getValueString')->with('mcp', 'excluded_calendar_objects', '', true)->willReturn($raw);
		$config->expects(self::once())->method('setValueString')->with('mcp', 'excluded_calendar_objects', $raw, true)->willReturn(true);
		$storage = new EventRuleConfig($config, new EventRuleDocument());
		self::assertSame($raw, $storage->read());
		$storage->write($raw);
	}

	/** @return void A malformed/oversized snapshot never reaches the underlying API write or delete. */
	public function testInvalidDocumentsAreRefusedBeforeStorage(): void {
		foreach (['{"v":2,"rules":[],"admissionRefs":[]}', str_repeat(' ', EventRuleDocument::MAX_BYTES + 1)] as $raw) {
			$config = $this->createMock(IAppConfig::class);
			$config->expects(self::never())->method('setValueString');
			$config->expects(self::never())->method('deleteKey');
			try { (new EventRuleConfig($config, new EventRuleDocument()))->write($raw); self::fail('Invalid config written'); }
			catch (PolicyUnavailable $error) { self::assertNull($error->getPrevious()); }
		}
	}

	/** @return void Explicit key removal uses deleteKey, never writing an ambiguous empty string. */
	public function testNullRestoresAbsenceThroughDeleteKey(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects(self::once())->method('deleteKey')->with('mcp', 'excluded_calendar_objects')->willReturn(true);
		$config->expects(self::never())->method('setValueString');
		(new EventRuleConfig($config, new EventRuleDocument()))->write(null);
	}

	/** @return void Backend failures are indeterminate and sanitized, never unrestricted or private exception chains. */
	public function testReadFailureIsUnavailableWithoutPrivateDetails(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('clearCache')->willThrowException(new RuntimeException('SECRET UID'));
		try { (new EventRuleConfig($config, new EventRuleDocument()))->read(); self::fail('Failed read became absence'); }
		catch (PolicyUnavailable $error) {
			self::assertNull($error->getPrevious());
			self::assertStringNotContainsString('SECRET', $error->getMessage());
		}
	}
}
