<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Settings;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Platform\Compat\AppEnablement;
use OCA\Mcp\OAuth\Connections\ConnectionList;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Logs\LogsAccess;
use OCA\Mcp\Modules\Files\Images\OcrSupport;
use OCA\Mcp\Access\Grants\Migration\GrantFoldGate;
use OCA\Mcp\Settings\Review\ReviewNotices;
use OCA\Mcp\Mcp\Activity\WriteActivitySetting;
use OCA\Mcp\Mcp\Audit\AuditLogState;
use OCA\Mcp\Mcp\Audit\WriteAuditSetting;
use OCA\Mcp\Mcp\Apps\ChatAppsSetting;
use OCA\Mcp\Mcp\Tools\ToolPresentation;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\Settings\ISettings;

/**
 * Admin page in the app's own "MCP for Cloud" section, in blocks: status (endpoint, service switch, version,
 * user summary), OAuth clients, hidden files & tags, OCR, the users × permissions matrix, the groups that may read
 * the server log and the active connections. The matrix, OAuth clients, tags and log groups are loaded and saved by
 * src/admin/matrix/start.js; the connections by src/shared/connections.js, all in js/mcp-admin.js.
 */
class AdminSettings implements ISettings {
	/** Product name of each optional app with a minimum version, as the administrator knows it in the app list. */
	public const APP_NAMES = ['deck' => 'Deck', 'spreed' => 'Talk', 'mail' => 'Mail', 'tables' => 'Tables', 'forms' => 'Forms', 'polls' => 'Polls', 'collectives' => 'Collectives', 'news' => 'News'];

	/**
	 * @param GrantPolicy $policy current admin grant policy
	 * @param IURLGenerator $urlGenerator native endpoint URL generator
	 * @param OcrSupport $ocr optional OCR capability
	 * @param IAppManager $appManager native app versions and enablement
	 * @param ConnectionList $connections active client counts
	 * @param LogsAccess $logs native log availability
	 * @param AdminPanels $panels public native panel renderer
	 * @param ReviewNotices|null $reviewNotices notices the administrator must review once; the container always supplies it
	 * @param GrantFoldGate|null $grantFoldGate reports modules paused by a pending permission migration
	 * @param ChatAppsSetting|null $chatApps the installation-wide setting for chat views
	 * @param WriteActivitySetting|null $writeActivity the installation-wide setting for publishing MCP writes to Activity
	 * @param WriteAuditSetting|null $writeAudit the installation-wide setting for recording MCP writes in the audit log
	 * @param IConfig|null $config native system configuration, read for the state of the audit log
	 */
	public function __construct(
		private GrantPolicy $policy,
		private IURLGenerator $urlGenerator,
		private OcrSupport $ocr,
		private IAppManager $appManager,
		private ConnectionList $connections,
		private LogsAccess $logs,
		private AdminPanels $panels,
		private ?ReviewNotices $reviewNotices = null,
		private ?GrantFoldGate $grantFoldGate = null,
		private ?ChatAppsSetting $chatApps = null,
		private ?WriteActivitySetting $writeActivity = null,
		private ?WriteAuditSetting $writeAudit = null,
		private ?IConfig $config = null,
	) {}

	/** @return TemplateResponse the rendered settings section */
	public function getForm(): TemplateResponse {
		try {
			// Eligible by an individual Allow or by a group that may grant it; connected needs both.
			$eligible = count($this->policy->flaggedUsers(GrantPolicy::ELIGIBLE_KEY));
			$connected = count($this->policy->connectedUsers());
		} catch (PolicyUnavailable) {
			// No total is better than a wrong one: the cards show a dash, never a fictitious zero.
			$eligible = $connected = null;
		}
		return new TemplateResponse('mcp', 'admin', [
			'renderAdminPanel' => [$this->panels, 'render'],
			'endpoint' => $this->urlGenerator->linkToRouteAbsolute('mcp.mcp.post'),
			'serviceEnabled' => $this->policy->globalEnabled(),
			'chatAppsEnabled' => $this->chatApps?->enabled() ?? true,
			'writeActivityEnabled' => $this->writeActivity?->enabled() ?? false,
			'writeAuditEnabled' => $this->writeAuditEnabled(),
			'auditLogState' => $this->config === null ? AuditLogState::Ready->value : AuditLogState::of($this->appManager, $this->config)->value,
			// Both pages keep these addresses in Nextcloud 34 and 35, while the names of their routes differ.
			'auditAppUrl' => $this->urlGenerator->getAbsoluteURL('/index.php/settings/apps/disabled/' . AuditLogState::APP),
			'logLevelUrl' => $this->urlGenerator->getAbsoluteURL('/index.php/settings/admin/logging'),
			'ocrActive' => $this->ocr->isActive(),
			'ocrUrl' => OcrSupport::APP_URL,
			'version' => $this->appManager->getAppVersion('mcp'),
			'eligibleUsers' => $eligible,
			'connectedUsers' => $connected,
			'activeConnections' => $this->connections->count(),
			'unsupportedApps' => $this->unsupportedApps(),
			'logsAvailable' => $this->logs->available(),
			'logType' => $this->logs->logType(),
			'reviewNotices' => $this->reviewNotices?->forAdmin() ?? [],
			'grantFoldBlocked' => array_map(ToolPresentation::moduleTitle(...), $this->grantFoldGate?->blocked() ?? []),
		], '');
	}

	/** @return bool state of the switch; off when it cannot be read, because nothing is recorded then */
	private function writeAuditEnabled(): bool {
		try {
			return $this->writeAudit?->enabled() ?? false;
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * Optional apps that are enabled but older than MCP supports: their tools are hidden, and the page says why.
	 *
	 * @return list<array{name:string, installed:string, required:string}> one entry per such app
	 */
	private function unsupportedApps(): array {
		return array_map(static fn (array $app): array => [
			'name' => self::APP_NAMES[$app['app']] ?? $app['app'],
			'installed' => $app['installed'],
			'required' => $app['required'],
		], AppEnablement::unsupported($this->appManager));
	}

	/** @return string settings section id, the app's own "MCP for Cloud" entry */
	public function getSection(): string {
		return AdminSection::ID;
	}

	/** @return int ordering within the section */
	public function getPriority(): int {
		return 50;
	}
}
