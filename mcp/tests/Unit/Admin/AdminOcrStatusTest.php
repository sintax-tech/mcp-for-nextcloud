<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Admin;

use OCA\Mcp\OAuth\Connections\ConnectionList;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Grants\Migration\{GrantFold, GrantFoldGate};
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\L10n\JsonL10n;
use OCA\Mcp\Settings\AdminSettings;
use OCA\Mcp\Modules\Files\Images\OcrSupport;
use OCP\App\IAppManager;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

/** The admin page tells whether Workflow OCR is active and never blocks on it. */
final class AdminOcrStatusTest extends TestCase {
	private function params(bool $active, ?GrantFoldGate $gate = null): array {
		$apps = $this->createMock(IAppManager::class);
		// The page also asks about the optional apps with a minimum version, for the unsupported-version notice.
		$apps->method('isEnabledForAnyone')->willReturnCallback(static fn (string $app): bool => $app === 'workflow_ocr' && $active);
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('globalEnabled')->willReturn(true);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturn('https://cloud.test/mcp');
		return (new AdminSettings($policy, $urls, new OcrSupport($apps), $apps, $this->connections(), $this->createMock(\OCA\Mcp\Access\Logs\LogsAccess::class), new \OCA\Mcp\Settings\AdminPanels($this->createMock(\OCP\Template\ITemplateManager::class)), grantFoldGate: $gate))->getForm()->getParams();
	}

	public function testPendingPermissionMigrationUsesTranslatedAppTitles(): void {
		$config = (new InMemoryConfig())->mock($this);
		$gate = new GrantFoldGate($config, [new GrantFold('test-title', 'calendar', [], [])]);
		Translator::use(new JsonL10n('pt_BR'));
		try {
			$this->assertSame(['Calendário'], $this->params(false, $gate)['grantFoldBlocked']);
		} finally {
			Translator::reset();
		}
	}

	private function connections(): ConnectionList {
		$connections = $this->createMock(ConnectionList::class);
		$connections->method('count')->willReturn(4);
		return $connections;
	}

	public function testStatusFollowsTheApp(): void {
		$this->assertTrue($this->params(true)['ocrActive']);
		$inactive = $this->params(false);
		$this->assertFalse($inactive['ocrActive']);
		$this->assertSame('https://apps.nextcloud.com/apps/workflow_ocr', $inactive['ocrUrl']);
	}

	/** The status block counts eligible users and, among them, those who activated their connection. */
	public function testStatusSummaryCountsEligibleAndConnectedUsers(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getAppVersion')->with('mcp')->willReturn('0.8.0');
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('flaggedUsers')->with(GrantPolicy::ELIGIBLE_KEY)->willReturn(['ana', 'bob', 'carl']);
		$policy->method('connectedUsers')->willReturn(['bob']);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturn('https://cloud.test/mcp');
		$params = (new AdminSettings($policy, $urls, new OcrSupport($apps), $apps, $this->connections(), $this->createMock(\OCA\Mcp\Access\Logs\LogsAccess::class), new \OCA\Mcp\Settings\AdminPanels($this->createMock(\OCP\Template\ITemplateManager::class))))->getForm()->getParams();
		$this->assertSame(['0.8.0', 3, 1, 4], [$params['version'], $params['eligibleUsers'], $params['connectedUsers'], $params['activeConnections']]);
	}

	public function testConnectedUsersCardExplainsItsDefinition(): void {
		$template = (string)AdminSources::readPath(dirname(__DIR__, 3) . '/templates/admin.php');
		$this->assertStringContainsString("Eligible users who activated their connection.", $template);
	}

	public function testTemplateShowsTheWarningLinkAndOcrmypdfNote(): void {
		$template = (string)AdminSources::readPath(dirname(__DIR__, 3) . '/templates/admin.php');
		$this->assertStringContainsString("\$_['ocrUrl']", $template);
		$this->assertStringContainsString('ocrmypdf', $template);
		$this->assertStringContainsString('rel="noopener noreferrer"', $template);
	}
}
