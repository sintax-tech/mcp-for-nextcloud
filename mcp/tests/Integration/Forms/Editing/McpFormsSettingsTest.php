<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Forms\Editing;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\Forms\FormsApiScene;
use OCA\Mcp\Tests\Integration\Forms\FormsResultsScene;
use OCA\Mcp\Tests\Integration\Forms\FormsScene;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\Http;
use OCA\Mcp\Tests\Integration\Support\LoginFactory;
use OCA\Mcp\Tests\Integration\Support\McpClient;
use OCA\Mcp\Tests\Integration\Support\ServiceSwitchFixture;
use OCP\Files\IRootFolder;
use OCP\BackgroundJob\IJobList;
use OCA\Forms\BackgroundJob\SendConfirmationMailJob;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** Exercises real Forms state and settings over MCP with native OCS verification. */
#[Group('forms')]
final class McpFormsSettingsTest extends IntegrationTestCase {
	private ?ServiceSwitchFixture $service = null;

	protected function setUp(): void {
		parent::setUp();
		if (getenv('MCP_IT_WITH_FORMS') !== '1') {
			self::markTestSkipped('Requires pinned Forms cell.');
		}
		$this->service = ServiceSwitchFixture::open();
	}

	protected function tearDown(): void {
		try {
			$this->service?->restore();
		} finally {
			parent::tearDown();
		}
	}

	/** The editor can change only the deadline. Native submit respects closed and reopened state. */
	public function testDeadlineEditorArchiveAndRespondentLifecycle(): void {
		$this->withForm(function (FormsApiScene $api, int $id, McpClient $owner, McpClient $editor): void {
			$path = "forms/$id";
			$q = $api->api(FormsScene::OWNER, 'POST', "$path/questions", ['type' => 'short', 'text' => 'Reply']);
			$before = $this->formSettings($api->api(FormsScene::OWNER, 'GET', $path));
			$args = ['form_id' => $id, 'expires' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400)];
			$api->api(FormsScene::OWNER, 'PATCH', $path, ['keyValuePairs' => ['lockedUntil' => null]]);
			$this->confirm($editor, 'forms_configure', $args, true);
			$before['expires'] = strtotime($args['expires']);
			self::assertSame($before, $this->formSettings($api->api(FormsScene::OWNER, 'GET', $path)));
			self::assertTrue($editor->tool('forms_set_state', ['form_id' => $id, 'state' => 'archive'])->isError());
			self::assertSame(0, $api->api(FormsScene::OWNER, 'GET', $path)['state']);

			$api->api(FormsScene::EDITOR, 'PATCH', $path, ['keyValuePairs' => ['lockedUntil' => null]]);
			$this->confirm($owner, 'forms_set_state', ['form_id' => $id, 'state' => 'close'], true);
			self::assertSame(1, $api->api(FormsScene::OWNER, 'GET', $path)['state']);
			$login = LoginFactory::basic(FormsScene::READER);
			$response = Http::request('POST', Http::BASE . '/ocs/v2.php/apps/forms/api/v3/' . "$path/submissions",
				['Authorization: ' . $login->authorization(), 'OCS-APIRequest: true', 'Content-Type: application/json'],
				json_encode(['answers' => [$q['id'] => ['Rejected']]], JSON_THROW_ON_ERROR));
			self::assertSame(403, $response['status'], $response['body']);
			$this->confirm($owner, 'forms_set_state', ['form_id' => $id, 'state' => 'open'], true);
			$api->api(FormsScene::READER, 'POST', "$path/submissions", ['answers' => [$q['id'] => ['Accepted']]]);
			self::assertSame(1, Server::get(\OCA\Forms\Db\SubmissionMapper::class)->countSubmissions($id, FormsScene::READER));

			$this->confirm($owner, 'forms_set_state', ['form_id' => $id, 'state' => 'archive'], true);
			self::assertSame(2, $api->api(FormsScene::OWNER, 'GET', $path)['state']);
			$this->confirm($owner, 'forms_set_state', ['form_id' => $id, 'state' => 'reactivate'], true);
			self::assertSame(1, $api->api(FormsScene::OWNER, 'GET', $path)['state']);
			$response = Http::request('POST', Http::BASE . '/ocs/v2.php/apps/forms/api/v3/' . "$path/submissions",
				['Authorization: ' . $login->authorization(), 'OCS-APIRequest: true', 'Content-Type: application/json'],
				json_encode(['answers' => [$q['id'] => ['Still closed']]], JSON_THROW_ON_ERROR));
			self::assertSame(403, $response['status'], $response['body']);
			$this->confirm($owner, 'forms_set_state', ['form_id' => $id, 'state' => 'archive'], true);
			$this->confirm($owner, 'forms_set_state', ['form_id' => $id, 'state' => 'close'], true);
			self::assertSame(1, $api->api(FormsScene::OWNER, 'GET', $path)['state']);
			$this->confirm($owner, 'forms_set_state', ['form_id' => $id, 'state' => 'open'], true);
			self::assertSame(0, $api->api(FormsScene::OWNER, 'GET', $path)['state']);

			if (version_compare((string)getenv('MCP_IT_FORMS_VERSION'), '5.5.0', '<')) {
				$opens = $owner->tool('forms_configure', ['form_id' => $id, 'opens' => '2029-01-02T03:04:05Z']);
				self::assertTrue($opens->isError());
				self::assertStringContainsString('5.5.0', $opens->text());
			}
		});
	}

	/** A native upload keeps its exact identity and bytes when the form title renames its folder. */
	public function testRetitlePreservesTheNativeUpload(): void {
		$fixture = FormsResultsScene::read();
		$id = $fixture['form'];
		$actor = FormsScene::OWNER;
		$api = new FormsApiScene();
		$policy = Server::get(GrantPolicy::class);
		$policy->setGrant($actor, 'forms', 'settings', true);
		$original = $api->api($actor, 'GET', "forms/$id")['title'];
		$files = Server::get(IRootFolder::class)->getUserFolder($actor);
		try {
			$before = $files->getById($fixture['fileId'])[0];
			$path = $before->getPath();
			self::assertSame(FormsResultsScene::CONTENT, $before->getContent());
			$client = new McpClient(LoginFactory::bearer($actor));
			$this->confirm($client, 'forms_configure', ['form_id' => $id, 'title' => 'FM48c renamed upload'], true);
			$after = $files->getById($fixture['fileId'])[0];
			self::assertNotSame($path, $after->getPath());
			self::assertStringContainsString("$id - FM48c renamed upload/", $after->getPath());
			self::assertSame(FormsResultsScene::CONTENT, $after->getContent());
		} finally {
			try {
				$api->api($actor, 'PATCH', "forms/$id", ['keyValuePairs' => ['title' => $original]]);
			} finally {
				$policy->setGrant($actor, 'forms', 'settings', false);
			}
		}
	}

	/** The optional local-only sink observes one email after submission and none while configuring. */
	public function testConfirmationEmailOnlySendsOnTheNextSubmission(): void {
		if (getenv('MCP_IT_FORMS_SMTP_CAPTURE') !== '1') {
			self::markTestSkipped('Requires the isolated Forms SMTP capture.');
		}
		$this->withForm(function (FormsApiScene $api, int $id, McpClient $owner): void {
			$path = "forms/$id";
			$question = $api->api(FormsScene::OWNER, 'POST', "$path/questions", ['type' => 'short', 'text' => 'Receipt address']);
			$qid = (int)$question['id'];
			$api->api(FormsScene::OWNER, 'PATCH', "$path/questions/$qid", ['keyValuePairs' => ['extraSettings' => ['validationType' => 'email']]]);
			$capture = '/mcp-it-tools/fm48c-mail.log';
			$before = file_get_contents($capture);
			self::assertSame([], $this->queuedConfirmationEmails($id));
			$subject = "FM48c receipt for form $id";
			$this->confirm($owner, 'forms_set_confirmation_email',
				['form_id' => $id, 'enabled' => true, 'recipient_question_id' => $qid, 'subject' => $subject, 'body' => 'Synthetic receipt body.'], true);
			self::assertSame($before, file_get_contents($capture));
			self::assertSame([], $this->queuedConfirmationEmails($id));
			$api->api(FormsScene::READER, 'POST', "$path/submissions", ['answers' => [$qid => ['receipt@example.test']]]);
			$jobs = $this->queuedConfirmationEmails($id);
			self::assertCount(1, $jobs);
			$jobs[0]->start(Server::get(IJobList::class));
			clearstatcache(true, $capture);
			$after = substr(file_get_contents($capture), strlen($before));
			self::assertSame(1, substr_count($after, 'Subject: ' . $subject));
			self::assertStringContainsString('receipt@example.test', $after);
			self::assertStringContainsString('Synthetic receipt body.', $after);
		});
	}

	/** @return list<\OCP\BackgroundJob\IJob> Only the current synthetic form's native confirmation jobs. */
	private function queuedConfirmationEmails(int $formId): array {
		$matches = [];
		foreach (Server::get(IJobList::class)->getJobsIterator(SendConfirmationMailJob::class, null, 0) as $job) {
			$argument = $job->getArgument();
			if (is_array($argument) && ($argument['formId'] ?? null) === $formId) {
				$matches[] = $job;
			}
		}
		return $matches;
	}

	/** @return array<string,mixed> Native metadata minus expected lock/timestamp effects. */
	private function formSettings(array $form): array {
		return array_diff_key($form, array_flip(['lockedBy', 'lockedUntil', 'lastUpdated']));
	}

	/** Creates one disposable native form with an editor and a respondent. */
	private function withForm(callable $exercise): void {
		$api = new FormsApiScene();
		$policy = Server::get(GrantPolicy::class);
		$id = $api->form('FM48c settings proof', ['description' => 'Preserve this description', 'submitMultiple' => true]);
		try {
			$api->share($id, 0, FormsScene::EDITOR, ['submit', 'edit']);
			$api->share($id, 0, FormsScene::READER, ['submit']);
			foreach ([FormsScene::OWNER, FormsScene::EDITOR] as $actor) {
				$policy->setGrant($actor, 'forms', 'settings', true);
			}
			$exercise($api, $id, new McpClient(LoginFactory::bearer(FormsScene::OWNER)),
				new McpClient(LoginFactory::bearer(FormsScene::EDITOR)));
		} finally {
			foreach ([FormsScene::OWNER, FormsScene::EDITOR] as $actor) {
				$policy->setGrant($actor, 'forms', 'settings', false);
			}
			$api->api(FormsScene::OWNER, 'DELETE', "forms/$id");
		}
	}

	/** Confirms the exact returned plan and requires verified native readback. */
	private function confirm(McpClient $client, string $tool, array $arguments, bool $shared): void {
		$preview = $client->tool($tool, $arguments);
		self::assertTrue($preview->ok(), $preview->describe());
		self::assertTrue($preview->structured()['requiresConfirmation']);
		$reply = $client->tool($tool, $arguments + ['confirm' => true, 'confirm_shared' => $shared,
			'plan_state' => $preview->structured()['plan_state']]);
		self::assertTrue($reply->ok(), $reply->describe());
		self::assertSame('applied', $reply->json()['status'], $reply->describe());
	}
}
