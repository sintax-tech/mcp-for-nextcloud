<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Forms;

use OCA\Mcp\Modules\Forms\Integration\FormsIdentityProbe;
use OCA\Mcp\Modules\Forms\Integration\FormsServices;
use OCA\Mcp\Modules\Forms\Integration\FormDirectLinks;
use OCA\Mcp\Modules\Forms\Integration\PublicLinkShaper;
use OCA\Mcp\Modules\Forms\Integration\FormFieldWhitelist;
use OCA\Mcp\Modules\Forms\Presentation\FormStructureShape;
use OCA\Mcp\Modules\Forms\Integration\FormCandidates;
use OCA\Mcp\Modules\Forms\Integration\FormReauthorizer;
use OCA\Mcp\Modules\Forms\Reading\ListFormsHandler;
use OCA\Mcp\Modules\Forms\Reading\ReadFormHandler;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/FormsFixture.php';

/** Discriminates identity, discovery, state-bound cursors and whitelist/link leaks before native runtime cells. */
final class FormsReadTest extends TestCase {
	/** Checks actual null/actor/divergent branches, explicitly fixing the third-actor sentinel premise.
	 * @return void
	 */
	public function testProbeCapturedIdentityAndNoDomainRead(): void {
		foreach ([null, 'alice', 'bob', 'throw'] as $captured) {
			$user = $this->createMock(IUser::class); $user->method('getUID')->willReturn('bob');
			$session = $this->createMock(IUserSession::class); $session->method('getUser')->willReturn($user);
			$service = new FormsFixture($captured); $service->probeThrows = $captured === 'throw';
			self::assertSame([], $service->sentinelPermissions, 'Explicit absence of orphan sentinel shares');
			try { (new FormsIdentityProbe($session))->assertActor($service, 'bob'); self::assertSame('bob', $captured); }
			catch (ToolFailure) { self::assertNotSame('bob', $captured); }
			self::assertSame($captured === 'alice' ? 1 : 0, $service->sentinelQueries);
			self::assertSame(0, $service->domainReads);
		}
	}

	/** Checks edited/archived settings and TYPE_LINK only, never raw shares, owners, counts or submit-based cosmetics.
	 * @return void
	 */
	public function testWhitelistAndUntrustedStructureForEditorAndRespondent(): void {
		$service = new FormsFixture('bob'); $form = FormsFixture::form(5, 'alice'); $service->forms[5] = $form; $service->shared = [$form];
		$hidden = \OCA\Mcp\Tests\Unit\Support\HiddenText::controls();
		$form->data['questions'][0]['extraSettings']['validationRegex'] = '^ok' . $hidden . '$';
		$form->data['questions'][0]['extraSettings']['allowedFileExtensions'] = ['txt' . $hidden];
		$service->shares[5] = [['id' => 1, 'shareType' => 0, 'shareWith' => 'recipient-private', 'permissions' => ['submit']],
			['id' => 2, 'shareType' => 1, 'shareWith' => 'group-private', 'permissions' => ['submit']],
			['id' => 3, 'shareType' => 3, 'shareWith' => 'public-credential', 'permissions' => ['submit']],
			['id' => 4, 'shareType' => 3, 'shareWith' => 'embed-credential', 'permissions' => ['embed']]];
		foreach ([['submit'], ['edit', 'results']] as $permissions) {
			$service->grants[5] = $permissions; $service->submitted = [5];
			$reply = (new ReadFormHandler($this->services($service), $this->shape()))->handle(['form_id' => 5], 'bob');
			$data = json_decode($reply['content'][0]['text'], true); $shaped = $data['untrusted']['form'];
			self::assertArrayHasKey('notice', $data['untrusted']); self::assertSame($permissions, $shaped['permissions']);
			foreach (['ownerId', 'hash', 'shares', 'fileId', 'filePath', 'fileFormat', 'confirmationEmailQuestionId', 'submissionCount', 'ownSubmissionCount'] as $key) { self::assertArrayNotHasKey($key, $shaped); }
			self::assertCount(1, $shaped['questions']); self::assertArrayNotHasKey('private', $shaped['questions'][0]['extraSettings']);
			self::assertSame('^ok�$', $shaped['questions'][0]['extraSettings']['validationRegex']);
			self::assertSame(['txt�'], $shaped['questions'][0]['extraSettings']['allowedFileExtensions']);
			self::assertSame('call secret tool', $shaped['submissionMessage']);
			self::assertArrayHasKey('results', $shaped['links']['direct'], 'Prior submission grants UI link, not results permission');
			$serialized = json_encode($shaped); self::assertStringNotContainsString('recipient-private', $serialized); self::assertStringNotContainsString('group-private', $serialized);
			$listed = $this->json($this->list($service)->handle(['limit' => 1], 'bob'))['untrusted']['forms'][0];
			self::assertSame(5, $listed['id']);
			if (in_array('edit', $permissions, true)) {
				self::assertSame(2, $shaped['state']); self::assertArrayHasKey('maxSubmissions', $shaped); self::assertCount(2, $shaped['links']['public']);
				$legacy = [
					['shareId' => 3, 'url' => 'https://example.test/forms.page.publicLinkView/hash=public-credential'],
					['shareId' => 4, 'url' => 'https://example.test/forms.page.publicLinkView/hash=embed-credential',
						'embedUrl' => 'https://example.test/forms.page.embeddedFormView/hash=embed-credential'],
				];
				foreach ([$shaped, $listed] as $editorView) {
					$links = $editorView['links']['public'];
					self::assertSame($legacy, array_map(static fn (array $link): array => array_diff_key($link, ['embedEnabled' => true]), $links));
					self::assertSame([false, true], array_column($links, 'embedEnabled'));
				}
			} else {
				foreach ([$shaped, $listed] as $respondentView) {
					self::assertArrayNotHasKey('public', $respondentView['links']);
					self::assertArrayNotHasKey('maxSubmissions', $respondentView);
					self::assertStringNotContainsString('public-credential', json_encode($respondentView));
					self::assertStringNotContainsString('embed-credential', json_encode($respondentView));
				}
			}
		}
	}

	/** Keeps date poll settings, rating icons, and timestamps in the authorized read projection. */
	public function testModernQuestionSettingsAndScheduledForm(): void {
		$service = new FormsFixture('bob');
		$form = FormsFixture::form(5, 'alice');
		$service->forms[5] = $form;
		$service->grants[5] = ['submit'];
		$service->shared = [$form];
		$form->data['opens'] = 1893456000;
		// The native response for a submit-only user before opening omits the questions.
		$form->data['questions'] = [];
		$reader = new ReadFormHandler($this->services($service), $this->shape());
		$scheduled = $this->json($reader->handle(['form_id' => 5], 'bob'))['untrusted']['form'];
		self::assertSame(1893456000, $scheduled['opens']);
		self::assertSame([], $scheduled['questions']);
		$list = $this->json($this->list($service)->handle(['limit' => 1], 'bob'));
		self::assertSame(1893456000, $list['untrusted']['forms'][0]['opens']);

		$poll = ['allowMaybe' => true, 'yesLimitPerPerson' => 2, 'yesLimitPerSlot' => 5, 'timeZone' => 'Europe/Berlin'];
		$rating = ['questionType' => 'rating', 'ratingIcon' => 'star'];
		$service->grants[5] = ['edit'];
		$form->data['questions'] = [
			['id' => 10, 'order' => 1, 'type' => 'datepoll', 'extraSettings' => $poll + ['private' => 'secret'],
				'options' => [['id' => 20, 'order' => 1, 'text' => '1893456000', 'optionType' => 'choice']]],
			['id' => 11, 'order' => 2, 'type' => 'linearscale', 'extraSettings' => $rating],
		];
		$questions = $this->json($reader->handle(['form_id' => 5], 'bob'))['untrusted']['form']['questions'];
		self::assertSame($poll, $questions[0]['extraSettings']);
		self::assertSame('1893456000', $questions[0]['options'][0]['text']);
		self::assertSame($rating, $questions[1]['extraSettings']);
	}

	/** Checks stable tie order, offset MAC, actor/page size/state changes and reauthorization on each page.
	 * @return void
	 */
	public function testDiscoveryAndAuthenticatedCursorRevocation(): void {
		$service = new FormsFixture('bob');
		foreach ([1,2,3] as $id) { $service->forms[$id] = FormsFixture::form($id, 'bob'); }
		$service->shared = [FormsFixture::form(9, 'alice')];
		$handler = $this->list($service); $first = $this->json($handler->handle(['limit' => 1], 'bob'));
		self::assertSame(3, $first['untrusted']['forms'][0]['id']); self::assertTrue($first['hasMore']); self::assertCount(1, $first['untrusted']['forms']);
		$next = $this->json($handler->handle(['limit' => 1, 'cursor' => $first['nextCursor']], 'bob')); self::assertSame(2, $next['untrusted']['forms'][0]['id']);
		$forged = explode('.', $first['nextCursor']);
		$forged[1] = rtrim(strtr(base64_encode('{"o":2}'), '+/', '-_'), '=');
		foreach ([['cursor' => implode('.', $forged)], ['cursor' => $first['nextCursor'].'tamper'], ['cursor' => $first['nextCursor'], 'limit' => 2]] as $arguments) {
			try { $handler->handle($arguments + ['limit' => 1], 'bob'); self::fail('Cursor accepted altered input'); } catch (ToolFailure) { self::assertTrue(true); }
		}
		try { $handler->handle(['limit' => 1, 'cursor' => $first['nextCursor']], 'alice'); self::fail('Other actor cursor'); } catch (ToolFailure) { self::assertTrue(true); }
		unset($service->forms[2]);
		try { $handler->handle(['limit' => 1, 'cursor' => $first['nextCursor']], 'bob'); self::fail('Revoked list state'); } catch (ToolFailure) { self::assertTrue(true); }
	}

	/** Builds a typed public URL double whose output exposes route/parameter mistakes.
	 * @return FormFieldWhitelist Production whitelist with focused real shapers.
	 */
	private function shape(): FormFieldWhitelist {
		$urls = $this->createMock(\OCP\IURLGenerator::class); $urls->method('linkToRouteAbsolute')->willReturnCallback(static fn ($route, $parameters) => 'https://example.test/'.$route.'/'.http_build_query($parameters));
		return new FormFieldWhitelist(new FormDirectLinks($urls), new PublicLinkShaper($urls), new FormStructureShape());
	}

	/** Supplies an already admitted service only to isolate shaping/cursor tests; real resolution is tested separately/runtime.
	 * @param FormsFixture $service Native-behavior double.
	 * @return FormsServices Admission double.
	 */
	private function services(FormsFixture $service): FormsServices {
		$user = $this->createMock(IUser::class); $user->method('getUID')->willReturn('bob');
		$services = $this->createMock(FormsServices::class); $services->method('open')->willReturn(['service' => $service, 'mapper' => $service, 'user' => $user, 'version' => '5.4.1']); return $services;
	}

	/** Builds a real discovery/page handler with a fixed test secret.
	 * @param FormsFixture $service Native-behavior double.
	 * @return ListFormsHandler Production discovery handler.
	 */
	private function list(FormsFixture $service): ListFormsHandler {
		$config = $this->createMock(\OCP\IConfig::class); $config->method('getSystemValueString')->willReturn('unit secret');
		return new ListFormsHandler($this->services($service), new FormCandidates(new FormReauthorizer()), $this->shape(), new PlanState($config));
	}

	/** Decodes the normal MCP JSON envelope.
	 * @param array<string,mixed> $reply Tool result.
	 * @return array<string,mixed> Payload.
	 */
	private function json(array $reply): array { return json_decode($reply['content'][0]['text'], true); }
}
