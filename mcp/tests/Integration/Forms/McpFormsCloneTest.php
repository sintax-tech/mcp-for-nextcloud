<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Forms;

use OCA\Forms\BackgroundJob\SendConfirmationMailJob;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\Forms\Editing\EditAppSettings;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\{LoginFactory, McpClient, ServiceSwitchFixture};
use OCP\BackgroundJob\IJobList;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** Real OAuth clone calls and independent native readback on Forms 5.5.2. */
#[Group('forms')]
final class McpFormsCloneTest extends IntegrationTestCase {
	/** @return void Verify private ownership, reset settings, fresh identities, email remap and native question insertion. */
	public function testClonesPreserveStructureWithoutResponsesOrShareAccess(): void {
		if (getenv('MCP_IT_WITH_FORMS') !== '1' || getenv('MCP_IT_FORMS_VERSION') !== '5.5.2') {
			self::markTestSkipped('Requires pinned Forms 5.5.2.');
		}
		$switch = ServiceSwitchFixture::open();
		$app = new EditAppSettings();
		$policy = Server::get(GrantPolicy::class);
		$api = new FormsApiScene();
		$id = $copy = null;
		try {
			$app->set('forms', 'allowConfirmationEmail', true);
			$policy->setGrant(FormsScene::EDITOR, 'forms', 'create', true);
			$policy->setGrant(FormsScene::EDITOR, 'forms', 'edit', true);
			$policy->setGrant(FormsScene::READER, 'forms', 'create', true);
			$id = $api->form('FM-48d fixture', ['submitMultiple' => true, 'allowEditSubmissions' => true, 'showExpiration' => true,
				'expires' => time() + 86400]);
			$path = "forms/$id";
			$scale = $api->api(FormsScene::OWNER, 'POST', "$path/questions", ['type' => 'linearscale', 'subtype' => 'promoter', 'text' => 'Recommend?']);
			$choice = $api->api(FormsScene::OWNER, 'POST', "$path/questions", ['type' => 'dropdown', 'text' => 'Choice']);
			$options = $api->api(FormsScene::OWNER, 'POST', "$path/questions/{$choice['id']}/options", ['optionTexts' => ['First', 'Second']]);
			self::assertCount(2, $options);
			$email = $api->api(FormsScene::OWNER, 'POST', "$path/questions", ['type' => 'short', 'text' => 'Address']);
			$api->api(FormsScene::OWNER, 'PATCH', "$path/questions/{$email['id']}", ['keyValuePairs' => ['extraSettings' => ['validationType' => 'email']]]);
			$api->share($id, 0, FormsScene::EDITOR, ['edit', 'submit']);
			$api->share($id, 0, FormsScene::READER, ['submit']);
			$api->api(FormsScene::READER, 'POST', "$path/submissions", ['answers' => [
				$scale['id'] => ['8'], $choice['id'] => [(string)$options[0]['id']],
			]]);
			$owner = new McpClient(LoginFactory::bearer(FormsScene::OWNER));
			$policy->setGrant(FormsScene::OWNER, 'forms', 'settings', true);
			$emailArgs = ['form_id' => $id, 'enabled' => true, 'recipient_question_id' => $email['id'],
				'subject' => 'Synthetic receipt', 'body' => 'Synthetic body'];
			$emailPlan = $owner->tool('forms_set_confirmation_email', $emailArgs);
			self::assertTrue($emailPlan->ok(), $emailPlan->describe());
			$enabled = $owner->tool('forms_set_confirmation_email', $emailArgs + ['confirm' => true,
				'confirm_shared' => true, 'plan_state' => $emailPlan->structured()['plan_state']]);
			self::assertTrue($enabled->ok(), $enabled->describe());
			$api->api(FormsScene::OWNER, 'PATCH', $path, ['keyValuePairs' => ['lockedUntil' => null]]);
			$before = $api->api(FormsScene::OWNER, 'GET', $path);
			self::assertSame(1, $before['submissionCount']);
			$editor = new McpClient(LoginFactory::bearer(FormsScene::EDITOR));
			$reader = new McpClient(LoginFactory::bearer(FormsScene::READER));
			$args = ['form_id' => $id];
			$tool = 'forms_clone_form';
			self::assertFalse($reader->tool($tool, $args)->ok());
			$plan = $editor->tool($tool, $args);
			self::assertTrue($plan->ok(), $plan->describe());
			self::assertTrue($plan->structured()['shared']);
			self::assertSame('FM-48d fixture', $plan->structured()['target']['title']);
			self::assertStringContainsString('FM-48d fixture', $plan->describe());
			self::assertTrue($plan->structured()['confirmationEmail']['enabled']);
			self::assertTrue($plan->structured()['confirmationEmail']['copiesRecipientQuestion']);
			$confirm = $args + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']];
			self::assertTrue($editor->tool($tool, $confirm)->json()['requiresConfirmation']);
			$done = $editor->tool($tool, $confirm + ['confirm_shared' => true]);
			self::assertTrue($done->ok(), $done->describe());
			$copy = $done->json()['formId'];
			self::assertNotSame($id, $copy);
			$cloned = $api->api(FormsScene::EDITOR, 'GET', "forms/$copy");
			self::assertSame($plan->structured()['copyTitle'], $cloned['title']);
			self::assertSame($cloned['title'], $done->json()['title']);
			self::assertSame(FormsScene::EDITOR, $cloned['ownerId']);
			self::assertSame([], $cloned['shares']);
			self::assertSame(['permitAllUsers' => false, 'showToAllUsers' => false], $cloned['access']);
			self::assertSame(0, $cloned['submissionCount']);
			self::assertSame(0, $cloned['expires']);
			self::assertFalse($cloned['submitMultiple']);
			self::assertFalse($cloned['allowEditSubmissions']);
			self::assertTrue($cloned['confirmationEmailEnabled']);
			self::assertSame($cloned['questions'][2]['id'], $cloned['confirmationEmailQuestionId']);
			self::assertSame($this->questionContent($before['questions']), $this->questionContent($cloned['questions']));
			self::assertSame($before, $api->api(FormsScene::OWNER, 'GET', $path));
			$jobs = Server::get(IJobList::class)->getJobsIterator(SendConfirmationMailJob::class, null, 0);
			foreach ($jobs as $job) {
				$argument = $job->getArgument();
				self::assertNotSame($copy, is_array($argument) ? ($argument['formId'] ?? null) : null);
			}

			$tool = 'forms_clone_question';
			$args += ['question_id' => $scale['id'], 'position' => 1];
			$plan = $editor->tool($tool, $args);
			self::assertTrue($plan->ok(), $plan->describe());
			self::assertTrue($plan->structured()['shared']);
			self::assertSame('FM-48d fixture', $plan->structured()['target']['title']);
			self::assertStringContainsString('FM-48d fixture', $plan->describe());
			$done = $editor->tool($tool, $args + ['confirm' => true, 'confirm_shared' => true,
				'plan_state' => $plan->structured()['plan_state']]);
			self::assertTrue($done->ok(), $done->describe());
			$edited = $api->api(FormsScene::OWNER, 'GET', $path);
			self::assertSame($done->json()['questionId'], $edited['questions'][0]['id']);
			self::assertSame($before['questions'][0]['extraSettings'], $edited['questions'][0]['extraSettings']);
			self::assertSame($before['questions'][0]['id'], $edited['questions'][1]['id']);
			self::assertSame($email['id'], $edited['confirmationEmailQuestionId']);
			self::assertSame(1, $edited['submissionCount']);
		} finally {
			if ($copy !== null) {
				$api->api(FormsScene::EDITOR, 'DELETE', "forms/$copy");
			}
			if ($id !== null) {
				$api->api(FormsScene::OWNER, 'DELETE', "forms/$id");
			}
			foreach ([[FormsScene::EDITOR, 'create'], [FormsScene::EDITOR, 'edit'], [FormsScene::READER, 'create'], [FormsScene::OWNER, 'settings']] as [$actor, $grant]) {
				$policy->setGrant($actor, 'forms', $grant, false);
			}
			$app->restore();
			$switch->restore();
		}
	}

	/**
	 * @param array $questions Native questions including stored option rows.
	 * @return array Questions and options without identity fields.
	 */
	private function questionContent(array $questions): array {
		return array_map(static function (array $question): array {
			unset($question['id'], $question['formId']);
			foreach ($question['options'] as &$option) {
				unset($option['id'], $option['questionId']);
			}
			return $question;
		}, $questions);
	}
}
