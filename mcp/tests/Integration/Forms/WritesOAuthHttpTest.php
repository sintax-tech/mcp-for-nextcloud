<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Forms;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Forms\FormsVersionProfiles;
use OCA\Mcp\Modules\Forms\Presentation\StructureMessages;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\NativeFileTree;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCP\App\IAppManager;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** All ten current Forms writes through real HTTP consent/PKCE, with native OCS and complete database digests. */
#[Group('forms')]
final class WritesOAuthHttpTest extends OAuthAccountTestCase {
	/** @return void Private create/edit/structure lifecycle; each effect has its own grant/preview/revocation/new-plan cycle. */
	public function testOAuthFormsLifecycleHasNativeStructureAndPreservesAnotherPrivateOwner(): void {
		if (getenv('MCP_IT_WITH_FORMS') !== '1') {
			self::markTestSkipped('Q3 Forms requires the pinned opt-in Forms cell; no OAuth Forms proof outside it');
		}
		$apps = Server::get(IAppManager::class);
		self::assertTrue($apps->isEnabledForUser('forms', $this->user));
		$apps->loadApp('forms');
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$other = null;
		$fixture = null;
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$other = Server::get(IUserManager::class)->createUser('mcp-it-gen-' . bin2hex(random_bytes(6)), bin2hex(random_bytes(24))) ?: null;
			self::assertInstanceOf(\OCP\IUser::class, $other);
			$fixture = new OAuthFormsFixture([$this->uid, $other->getUID()]);
			$foreign = (int)$fixture->api($other->getUID(), 'POST', 'forms')['id'];
			$fixture->api($other->getUID(), 'PATCH', "forms/$foreign", ['keyValuePairs' => ['title' => 'Q3 private control']]);
			$privateQuestion = $fixture->api($other->getUID(), 'POST', "forms/$foreign/questions", ['type' => 'short', 'text' => 'Q3 private question']);
			$privateBefore = hash('sha256', json_encode($fixture->api($other->getUID(), 'GET', "forms/$foreign"), JSON_THROW_ON_ERROR));
			$snapshot = fn (): array => [FormsState::database(), NativeFileTree::read($this->uid), NativeFileTree::read($other->getUID())];
			$filesBefore = [$snapshot()[1], $snapshot()[2]];
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			$made = $flow->confirm('forms_create_form', ['title' => 'Q3 OAuth form', 'description' => 'Q3 description', 'questions' => [
				['type' => 'short', 'text' => 'Q3 name'], ['type' => 'dropdown', 'text' => 'Q3 choice', 'options' => ['First', 'Second']],
			]], 'forms', 'create', $snapshot);
			self::assertSame('complete', $made->json()['status']);
			$id = (int)$made->json()['applied']['formId'];
			self::assertSame([$id], $fixture->ids($this->uid), 'Exactly one native form belongs to the OAuth actor');
			$read = fn (): array => $fixture->api($this->uid, 'GET', "forms/$id");
			$form = $read();
			self::assertSame('Q3 OAuth form', $form['title']);
			self::assertSame('Q3 description', $form['description']);
			self::assertSame(['permitAllUsers' => false, 'showToAllUsers' => false], $form['access']);
			self::assertCount(2, $form['questions']);
			[$first, $choice] = array_column($form['questions'], 'id');
			Server::get(GrantPolicy::class)->setGrant($this->uid, 'forms', 'edit', true);
			$before = $snapshot();
			OAuthRefusal::tool($client->tool('forms_update_question', ['form_id' => $foreign, 'question_id' => $privateQuestion['id'], 'changes' => ['text' => 'Refused']]));
			self::assertSame($before, $snapshot());
			$added = $flow->confirm('forms_add_question', ['form_id' => $id, 'type' => 'short', 'text' => 'Q3 extra'], 'forms', 'edit', $snapshot);
			$extra = (int)$added->json()['questionId'];
			self::assertSame([$first, $choice, $extra], array_column($read()['questions'], 'id'));
			$target = ['form_id' => $id, 'question_id' => $extra];
			$flow->confirm('forms_update_question', $target + ['changes' => ['text' => 'Q3 revised', 'description' => 'Preserved on type change', 'required' => true]], 'forms', 'edit', $snapshot);
			$question = array_column($read()['questions'], null, 'id')[$extra];
			self::assertSame('Q3 revised', $question['text']);
			self::assertTrue($question['isRequired']);
			$version = (string)$apps->getAppVersion('forms');
			self::assertSame(getenv('MCP_IT_FORMS_VERSION'), $version, 'The actual Forms version matches the pinned cell');
			$profile = FormsVersionProfiles::get($version);
			self::assertNotNull($profile, 'The installed Forms pin has a source-proven profile');
			if ($profile['updateQuestionAllowsType']) {
				$flow->confirm('forms_change_question_type', $target + ['type' => 'long'], 'forms', 'edit', $snapshot);
				self::assertSame('long', array_column($read()['questions'], null, 'id')[$extra]['type']);
			} else {
				// This pin cannot issue a type-change plan. A real edit token prevents missing-state validation from standing in for the native restriction.
				$editPlan = $client->tool('forms_update_question', $target + ['changes' => ['text' => 'Q3 revised']]);
				self::assertTrue($editPlan->ok(), $editPlan->describe());
				$before = $snapshot();
				foreach ([false, true] as $confirm) {
					OAuthRefusal::toolText($client->tool('forms_change_question_type', $target + ['type' => 'long', 'confirm' => $confirm,
						'plan_state' => $editPlan->structured()['plan_state']]), StructureMessages::typeChangeUnavailable($version));
					self::assertSame($before, $snapshot(), 'A restricted pin never attempts the type change');
				}
				self::assertSame('short', array_column($read()['questions'], null, 'id')[$extra]['type']);
			}
			self::assertSame('Preserved on type change', array_column($read()['questions'], null, 'id')[$extra]['description']);
			$before = $snapshot();
			OAuthRefusal::rpc($client->tool('forms_change_question_type', $target + ['type' => 'grid']), -32602);
			self::assertSame($before, $snapshot());
			$flow->confirm('forms_reorder_questions', ['form_id' => $id, 'question_ids' => [$extra, $first, $choice]], 'forms', 'edit', $snapshot);
			self::assertSame([$extra, $first, $choice], array_column($read()['questions'], 'id'));
			$target = ['form_id' => $id, 'question_id' => $choice];
			$options = $flow->confirm('forms_add_option', $target + ['texts' => ['Third'], 'option_type' => 'choice'], 'forms', 'edit', $snapshot);
			$option = (int)$options->json()['optionIds'][0];
			$choices = array_column($read()['questions'], null, 'id')[$choice]['options'];
			self::assertSame(['First', 'Second', 'Third'], array_column($choices, 'text'));
			$flow->confirm('forms_update_option', $target + ['option_id' => $option, 'changes' => ['text' => 'Third revised']], 'forms', 'edit', $snapshot);
			$choices = array_column($read()['questions'], null, 'id')[$choice]['options'];
			self::assertSame('Third revised', array_column($choices, 'text', 'id')[$option]);
			$reversed = array_reverse(array_column($choices, 'id'));
			$flow->confirm('forms_reorder_options', $target + ['option_ids' => $reversed], 'forms', 'edit', $snapshot);
			self::assertSame($reversed, array_column(array_column($read()['questions'], null, 'id')[$choice]['options'], 'id'));
			$flow->confirm('forms_delete_option', $target + ['option_id' => $option], 'forms', 'edit', $snapshot);
			self::assertSame(['Second', 'First'], array_column(array_column($read()['questions'], null, 'id')[$choice]['options'], 'text'));
			$flow->confirm('forms_delete_question', ['form_id' => $id, 'question_id' => $extra], 'forms', 'edit', $snapshot);
			self::assertSame([$first, $choice], array_column($read()['questions'], 'id'));
			$orders = [];
			foreach (Server::get(\OCA\Forms\Db\QuestionMapper::class)->findByForm($id, true) as $question) {
				$orders[$question->getId()] = $question->getOrder();
			}
			self::assertSame(0, $orders[$extra] ?? null, 'The deleted question is retained in native history');
			self::assertSame($this->uid, Server::get(\OCA\Forms\Db\FormMapper::class)->findById($id)->getLockedBy(), 'The native editing lock belongs to the OAuth actor');
			self::assertSame($privateBefore, hash('sha256', json_encode($fixture->api($other->getUID(), 'GET', "forms/$foreign"), JSON_THROW_ON_ERROR)), 'The private control form is unchanged');
			self::assertSame($filesBefore, [$snapshot()[1], $snapshot()[2]], 'Text/choice operations create no native Files artifact');
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$primary = $failure;
			try { $fixture?->close($failure); }
			catch (\Throwable $cleanup) { $failure ??= $cleanup; }
			try { $other?->delete(); }
			catch (\Throwable $cleanup) {
				$failure ??= $cleanup;
				@file_put_contents('/tmp/mcp-it-observations.txt', sprintf("[Q3 Forms user cleanup] class=%s code=%s\n", $cleanup::class, (string)$cleanup->getCode()), FILE_APPEND);
			}
			$session->close($failure);
			if ($primary === null && $failure !== null) { throw $failure; }
		}
	}
}
