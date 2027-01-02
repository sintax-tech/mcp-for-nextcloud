<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Modules\Mail\Integration\{MailFlagBatchSupport, MailProfileAvailability, MailVersionProfile};
use OCA\Mcp\Modules\Mail\MailModule;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** Version restrictions fail closed without resolving any tool or native service. */
final class MailProfileAvailabilityTest extends TestCase {
	/** @return void Ships the pin for the complete native signature profile. */
	public function testTheFixturePinsTheProfile(): void {
		$fixture = json_decode(file_get_contents(__DIR__ . '/../../../fixtures/nextcloud-api/mail-6-0-1.json'), true, flags: JSON_THROW_ON_ERROR);
		self::assertSame('6.0.1', $fixture['version']);
		self::assertSame('8066d5158a561dd37c211fcef262a2af1bba2344518328b58e70237384889a80', $fixture['sha256']);
		self::assertSame(MailVersionProfile::SIGNATURES, $fixture['signatures']);
	}

	/** @return void Legacy discovery survives, including when Mail version is unavailable. */
	public function testLegacyDiscovery(): void {
		foreach (['5.0.0', '5.12.5', ''] as $version) {
			[$module, $availability] = $this->module($version);
			self::assertCount(count(MailModule::catalog()), $module->definitions());
			self::assertNull($availability->capabilityReason());
		}
	}

	/** @return void Unpinned versions and the exact version with missing native signatures refuse discovery. */
	public function testUnprovedProfilesAreClosed(): void {
		foreach (['6.0.0', '6.0.1', '6.0.1-rc.1', '6.0.2', '6.1.0', '7.0.0'] as $version) {
			[$module, $availability] = $this->module($version);
			self::assertSame([], $module->definitions(), $version);
			$reason = $availability->capabilityReason();
			self::assertSame('mail_profile_unsupported', $reason['code'], $version);
			self::assertContains('mail_move_message', $reason['tools']);
			self::assertContains('mail_create_draft', $reason['tools']);
		}
	}

	/** @return void Every Mail 6 release with matching native signatures publishes the verified paths. */
	public function testMail6RangeWithMatchingSignaturesIsOpen(): void {
		foreach (['6.0.0', '6.0.2', '6.1.0'] as $version) {
			[$module, $availability] = $this->module($version, true);
			$definitions = array_column($module->definitions(), null, 'name');
			self::assertArrayHasKey('mail_list_tags', $definitions, $version);
			self::assertArrayHasKey('mail_create_draft', $definitions, $version);
			self::assertSame('mail_profile_deferred', $availability->capabilityReason()['code'], $version);
		}
		[$module] = $this->module('7.0.0', true);
		self::assertSame([], $module->definitions());
	}

	/** @return void Missing native sync signatures disable sync while cached reads stay available. */
	public function testUnsupportedSyncSurfaceIsNotPublished(): void {
		$apps = $this->createStub(IAppManager::class);
		$apps->method('getAppVersion')->willReturn('5.7.0');
		$version = new MailVersionProfile($apps);
		$sync = new \OCA\Mcp\Modules\Mail\Integration\MailSyncProfile($apps, $version);
		$availability = new MailProfileAvailability($version, new MailFlagBatchSupport($apps), $apps, $sync);
		$definitions = array_column((new MailModule($this->createStub(ContainerInterface::class), $availability))->definitions(), null, 'name');
		self::assertArrayNotHasKey('mail_sync', $definitions);
		foreach (['mail_list_messages', 'mail_search_messages', 'mail_list_mailboxes'] as $name) {
			self::assertArrayNotHasKey('sync_before', $definitions[$name]['inputSchema']['properties']);
			self::assertArrayNotHasKey('live', $definitions[$name]['inputSchema']['properties']);
			self::assertStringNotContainsString('sync_before', $definitions[$name]['description']);
		}
	}

	/** @return void Mail 6 exposes body search and tag writes while the deferred tools stay closed. */
	public function testPinnedProfilePublishesOnlyVerifiedPaths(): void {
		[$module, $availability] = $this->module('6.0.1', true);
		$definitions = array_column($module->definitions(), null, 'name');
		self::assertArrayHasKey('mail_list_tags', $definitions);
		foreach (['mail_create_draft', 'mail_send_draft', 'mail_reply_message'] as $available) {
			self::assertArrayHasKey($available, $definitions);
			self::assertNotContains($available, $availability->capabilityReason()['tools']);
		}
		self::assertArrayHasKey('subject', $definitions['mail_search_messages']['inputSchema']['properties']);
		self::assertArrayHasKey('body', $definitions['mail_search_messages']['inputSchema']['properties']);
		self::assertArrayHasKey('mail_set_tags', $definitions);
		self::assertNotContains('tags', $availability->capabilityReason()['operations']);
		foreach (['mail_read_attachment', 'mail_save_attachment', 'mail_send_message'] as $hidden) {
			self::assertArrayNotHasKey($hidden, $definitions);
			self::assertContains($hidden, $availability->capabilityReason()['tools']);
		}
	}

	/** @param string $version Installed Mail version. @param bool $native Whether to provide the Mail 6 native shapes. @return array{MailModule, MailProfileAvailability} Discovery and inspector. */
	private function module(string $version, bool $native = false): array {
		$apps = $this->createStub(IAppManager::class);
		$apps->method('getAppVersion')->with('mail')->willReturn($version);
		$apps->method('isEnabledForAnyone')->with('mail')->willReturn(true);
		$availability = new MailProfileAvailability(new MailVersionProfile($apps, $native ? static fn (): bool => true : null), new MailFlagBatchSupport($apps, static fn (): bool => true), $apps);
		$container = $this->createMock(ContainerInterface::class);
		$container->expects(self::never())->method('get');
		return [new MailModule($container, $availability), $availability];
	}
}
