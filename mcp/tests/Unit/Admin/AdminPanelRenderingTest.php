<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Admin;

use OCA\Mcp\Settings\AdminPanels;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\Template\ITemplate;
use OCP\Template\ITemplateManager;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/** Exact rendered markup and public native rendering contract of the five admin panels. */
final class AdminPanelRenderingTest extends TestCase {
	/** @return void every original conditional branch renders identical bytes and assets */
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testPanelsPreserveTheWholeRenderedPage(): void {
		require __DIR__ . '/AdminTemplateRuntime.php';
		$app = dirname(__DIR__, 3);
		$oracle = (string)file_get_contents($app . '/tests/fixtures/admin-template-before.php');
		$this->assertSame('364899c6e7c32b86924da5ca2cf5ccaa5413b8bbec4e14e01e990e2f5f6e7fa6', hash('sha256', str_replace("dirname(__DIR__, 2) . '/templates/", "__DIR__ . '/", $oracle)));
		$confirmationPolicies = (string)file_get_contents($app . '/tests/fixtures/admin-confirmation-policies.html');
		$this->assertNotSame('', $confirmationPolicies);
		$manager = $this->createMock(ITemplateManager::class);
		$names = [];
		$expected = [];
		$manager->expects($this->exactly(240))->method('getTemplate')->willReturnCallback(
			function (string $appName, string $name, string $renderAs, bool $registerCall) use ($app, &$names, &$expected): ITemplate {
				$this->assertSame('mcp', $appName);
				$this->assertSame(TemplateResponse::RENDER_AS_BLANK, $renderAs);
				$this->assertFalse($registerCall);
				$names[] = $name;
				$template = $this->createMock(ITemplate::class);
				$assigned = ['cspNonce' => 'child-nonce', 'requesttoken' => ''];
				$template->expects($this->exactly(count($expected)))->method('assign')->willReturnCallback(static function (string $key, mixed $value) use (&$assigned): void { $assigned[$key] = $value; });
				$template->expects($this->once())->method('fetchPage')->willReturnCallback(function (array $parameters) use ($app, $name, &$expected, &$assigned): string {
					$this->assertSame($expected, $parameters);
					$runtime = array_merge($parameters, $assigned);
					$this->assertSame($expected, $runtime, 'native internal variables must not replace the parent context');
					return AdminTemplateRuntime::render($app . '/templates/' . $name . '.php', $runtime);
				});
				return $template;
			});
		$renderer = new AdminPanels($manager);
		for ($flags = 0; $flags < 8; $flags++) {
			foreach ([null, 7] as $count) {
				foreach ([[], [['name' => '<Deck & "cards">', 'installed' => '1.0<old>', 'required' => '2.0&new']],
					[['name' => '<Deck & "cards">', 'installed' => '1.0<old>', 'required' => '2.0&new'],
					 ['name' => 'Tables <&> "rows"', 'installed' => '0.1<&>', 'required' => '1.0"new"']]] as $unsupportedApps) {
					$expected = [
						'endpoint' => 'https://cloud.test/?a=<tag>&b="quoted"', 'version' => '<release & "version">',
						'serviceEnabled' => (bool)($flags & 1), 'chatAppsEnabled' => (bool)($flags & 1), 'writeActivityEnabled' => (bool)($flags & 2), 'writeAuditEnabled' => (bool)($flags & 4), 'auditLogState' => ['ready', 'app', 'level', 'conditional'][$flags % 4],
						'auditAppUrl' => 'https://cloud.test/apps?a&b', 'logLevelUrl' => 'https://cloud.test/logging?a&b', 'ocrActive' => (bool)($flags & 2), 'logsAvailable' => (bool)($flags & 4),
						'ocrUrl' => 'https://apps.test/?a="ocr"&b=<tag>', 'logType' => '<syslog & "remote">',
						'eligibleUsers' => $count, 'connectedUsers' => $count, 'activeConnections' => 4, 'unsupportedApps' => $unsupportedApps,
						'requesttoken' => 'same-token', 'cspNonce' => 'same-nonce', 'renderAdminPanel' => [$renderer, 'render'],
					];
					\OCP\Util::$assets = [];
					$headers = headers_list();
					$before = AdminTemplateRuntime::render($app . '/tests/fixtures/admin-template-before.php', $expected);
					// Preserve the frozen panel oracle, adding only the approved EX item-protection section.
					$anchor = '    </div>' . "\n\n" . '    <div role="tabpanel" id="mcp-panel-advanced"';
					$section = '    <div class="section mcp-block" id="mcp-block-item-protections">' . "\n"
						. '        <h2>Protected items</h2>' . "\n"
						. '        <div id="mcp-item-protections"></div>' . "\n" . '    </div>' . "\n";
					$this->assertSame(1, substr_count($before, $anchor));
					$before = str_replace($anchor, $section . $anchor, $before);
					// UP-65 adds only the chat attachment settings card to the frozen overview.
					$overviewEnd = "        </div>\n" . '        <p class="settings-hint mcp-hint">Paste the endpoint';
					$this->assertSame(1, substr_count($before, $overviewEnd));
					$attachmentCard = <<<'HTML'
					            <div class="mcp-card mcp-card-wide" id="mcp-chat-attachments">
					                <span class="mcp-card-label" id="mcp-chat-attachments-title">Chat attachments</span>
					                <label><input type="checkbox" id="mcp-chat-attachments-enabled"> Let the AI save files attached in the chat (needs the files.import_url permission per user)</label>
					                <label for="mcp-chat-attachments-hosts">Allowed origins, one exact host name per line</label>
					                <textarea id="mcp-chat-attachments-hosts" rows="3" spellcheck="false" aria-describedby="mcp-chat-attachments-hosts-hint mcp-chat-attachments-info"></textarea>
					                <span class="mcp-hint" id="mcp-chat-attachments-hosts-hint">OpenAI attachment hosts include files.oaiusercontent.com, sdmntprcentralus.oaiusercontent.com, oaisdmntprcentralus.blob.core.windows.net. If a host is refused, the error shows the exact name to allow.</span>
					                <span>
					                    <label for="mcp-chat-attachments-limit">Largest attachment</label>
					                    <input type="number" id="mcp-chat-attachments-limit" class="mcp-checkout-limit" min="1" max="512" step="1" inputmode="numeric">
					                    <span>MiB</span>
					                    <button type="button" id="mcp-chat-attachments-save">Save</button>
					                    <span class="mcp-status" id="mcp-chat-attachments-status" aria-live="polite"></span>
					                </span>
					                <span class="mcp-hint" id="mcp-chat-attachments-info"></span>
					            </div>
					HTML;
					$before = str_replace($overviewEnd, $attachmentCard . "\n" . $overviewEnd, $before);
					// BT-85 adds the limit of a file inside a call to the checkout limit card.
					$checkoutInfo = '                <span class="mcp-hint" id="mcp-checkout-limit-info"></span>' . "\n";
					$this->assertSame(1, substr_count($before, $checkoutInfo));
					$inlineLimit = <<<'HTML'
					                <label class="mcp-card-label" for="mcp-inline-limit">File size limit inside a call</label>
					                <span>
					                    <input type="number" id="mcp-inline-limit" class="mcp-checkout-limit" min="1" max="4096" step="1" inputmode="numeric" aria-describedby="mcp-inline-limit-info">
					                    <span>KiB</span>
					                    <button type="button" id="mcp-inline-limit-save">Save</button>
					                    <span class="mcp-status" id="mcp-inline-limit-status" aria-live="polite"></span>
					                </span>
					                <span class="mcp-hint" id="mcp-inline-limit-info"></span>
					HTML;
					$before = str_replace($checkoutInfo, $checkoutInfo . $inlineLimit . "\n", $before);
					$checked = $expected['chatAppsEnabled'] ? 'checked' : '';
					$anchor = "            <div class=\"mcp-card\">\n" . '                <span class="mcp-card-label">App version';
					$chatViewsCard = <<<HTML
					            <div class="mcp-card">
					                <span class="mcp-card-label">Chat views</span>
					                <span>
					                    <input type="checkbox" class="checkbox" id="mcp-chat-apps" aria-describedby="mcp-chat-apps-status" $checked>
					                    <label for="mcp-chat-apps">Show views in compatible chats</label>
					                    <span class="mcp-status" id="mcp-chat-apps-status" role="status"></span>
					                </span>
					            </div>
					HTML;
					$this->assertSame(1, substr_count($before, $anchor));
					// AC-50f3 adds the switch that shows MCP writes in Activity, after the chat views.
					$published = $expected['writeActivityEnabled'] ? 'checked' : '';
					$activityCard = <<<HTML
					            <div class="mcp-card">
					                <span class="mcp-card-label">Activity</span>
					                <span>
					                    <input type="checkbox" class="checkbox" id="mcp-write-activity" aria-describedby="mcp-write-activity-hint mcp-write-activity-status" $published>
					                    <label for="mcp-write-activity">Show actions through MCP in Activity</label>
					                    <span class="mcp-status" id="mcp-write-activity-status" role="status"></span>
					                </span>
					                <span class="mcp-hint" id="mcp-write-activity-hint">Each user sees only their own actions, with the tool and the app, never titles or content.</span>
					            </div>
					HTML;
					// AC-50f3c adds the switch of the audit log, with what keeps the server from writing it.
					$recorded = $expected['writeAuditEnabled'] ? 'checked' : '';
					$missing = [
						'ready' => '',
						'app' => '                <span class="mcp-hint" id="mcp-write-audit-missing">Nothing is recorded now: the Auditing / Logging app, which comes with Nextcloud, is disabled. <a href="https://cloud.test/apps?a&amp;b">Open Apps</a></span>' . "\n",
						'level' => '                <span class="mcp-hint" id="mcp-write-audit-missing">Nothing is recorded now: the log level of the server discards these entries. Set it to Info in Logging. The server log will also grow faster. <a href="https://cloud.test/logging?a&amp;b">Open Logging</a></span>' . "\n",
						'conditional' => '                <span class="mcp-hint" id="mcp-write-audit-missing">Custom log conditions are set on this server. Which entries are kept depends on the rules that apply to each entry and on the global log level. Check them in Logging. <a href="https://cloud.test/logging?a&amp;b">Open Logging</a></span>' . "\n",
					][$expected['auditLogState']];
					$auditCard = <<<HTML
					            <div class="mcp-card">
					                <span class="mcp-card-label">Audit log</span>
					                <span>
					                    <input type="checkbox" class="checkbox" id="mcp-write-audit" aria-describedby="mcp-write-audit-hint mcp-write-audit-status" $recorded>
					                    <label for="mcp-write-audit">Record actions through MCP in the audit log</label>
					                    <span class="mcp-status" id="mcp-write-audit-status" role="status"></span>
					                </span>
					                <span class="mcp-hint" id="mcp-write-audit-hint">Records the account, tool, app and result for the actions of all users. When an item is confirmed, the log also includes its type and ID. Titles, paths and content are omitted. The Auditing / Logging app decides where the log is and how long it is kept.</span>
					$missing            </div>
					HTML;
					$before = str_replace($anchor, $chatViewsCard . "\n" . $activityCard . "\n" . $auditCard . "\n" . $anchor, $before);
					// NW-62 adds one status element before the matrix controls for News compatibility refusals.
					$matrixControls = "        <div class=\"mcp-toolbar\">\n" . '            <input type="search" id="mcp-search"';
					$newsStatus = '        <p id="mcp-news-compatibility" class="mcp-unsupported-app" role="status" hidden></p>';
					$this->assertSame(1, substr_count($before, $matrixControls));
					$before = str_replace($matrixControls, $newsStatus . "\n" . $matrixControls, $before);
					$groupEditor = '    <div class="section mcp-block" id="mcp-group-editor">';
					$this->assertSame(1, substr_count($before, $groupEditor));
					$before = str_replace($groupEditor, $confirmationPolicies . $groupEditor, $before);
					$assets = \OCP\Util::$assets;
					\OCP\Util::$assets = [];
					$after = AdminTemplateRuntime::render($app . '/templates/admin.php', $expected);
					$this->assertSame($before, $after);
					$this->assertSame([['script', 'mcp', 'mcp-admin'], ['style', 'mcp', 'admin']], $assets);
					$this->assertSame($assets, \OCP\Util::$assets);
					$this->assertSame($headers, headers_list());
					$this->assertSame(['admin/overview', 'admin/access', 'admin/clients', 'admin/protection', 'admin/advanced'], array_splice($names, 0));
				}
			}
		}
	}
}
