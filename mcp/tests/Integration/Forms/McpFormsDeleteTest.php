<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Forms;

use OCA\Forms\Db\{UploadedFile, UploadedFileMapper};
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\{LoginFactory, McpClient, ServiceSwitchFixture};
use OCP\Files\{Folder, IRootFolder, NotFoundException};
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** Runs irreversible empty-form deletion and safe refusals over real OAuth and pinned Forms 5.5.2. */
#[Group('forms')]
final class McpFormsDeleteTest extends IntegrationTestCase {
	/** @return void Real permanent deletion, shared confirmation, owner-only admission, and live response guard. */
	public function testClosedEmptyFormDisappearsAndUnsafeFormsSurvive(): void {
		$this->requirePin();
		$switch = ServiceSwitchFixture::open();
		$policy = Server::get(GrantPolicy::class);
		$api = new FormsApiScene();
		$ids = [];
		try {
			$policy->setGrant(FormsScene::OWNER, 'forms', 'delete', true);
			$policy->setGrant(FormsScene::EDITOR, 'forms', 'delete', true);
			$owner = new McpClient(LoginFactory::bearer(FormsScene::OWNER));
			$editor = new McpClient(LoginFactory::bearer(FormsScene::EDITOR));
			$empty = $ids[] = $api->form('FM-48h verified deletion');
			$api->api(FormsScene::OWNER, 'POST', "forms/$empty/questions", ['type' => 'short', 'text' => 'Trial']);
			$share = $api->share($empty, 0, FormsScene::EDITOR, ['edit', 'submit']);
			$link = $api->share($empty, 3, '', ['submit']);
			self::assertFalse($owner->tool('forms_delete_form', ['form_id' => $empty])->ok());
			$this->state($api, $empty, 1);
			self::assertFalse($editor->tool('forms_delete_form', ['form_id' => $empty])->ok());
			$plan = $owner->tool('forms_delete_form', ['form_id' => $empty]);
			self::assertTrue($plan->ok(), $plan->describe());
			$impact = $plan->structured();
			self::assertFalse($impact['trash']);
			self::assertSame('FM-48h verified deletion', $impact['target']['text']);
			self::assertStringContainsString('FM-48h verified deletion', $plan->describe());
			self::assertSame('Trial', $impact['questions'][0]['text']);
			self::assertSame($share['id'], $impact['shares'][0]['shareId']);
			self::assertSame([$link['id']], $impact['publicLinkIds']);
			self::assertStringNotContainsString($link['shareWith'], json_encode($impact, JSON_THROW_ON_ERROR));
			$args = ['form_id' => $empty, 'confirm' => true, 'plan_state' => $impact['plan_state']];
			self::assertTrue($owner->tool('forms_delete_form', $args)->json()['requiresConfirmation']);
			$done = $owner->tool('forms_delete_form', $args + ['confirm_shared' => true]);
			self::assertTrue($done->ok(), $done->describe());
			self::assertTrue($done->json()['deleted']);
			unset($ids[0]);
			self::assertNotContains($empty, array_column($api->api(FormsScene::OWNER, 'GET', 'forms?type=owned'), 'id'));

			$answered = $ids[] = $api->form('FM-48h keep this submission');
			$question = $api->api(FormsScene::OWNER, 'POST', "forms/$answered/questions", ['type' => 'short', 'text' => 'Answer']);
			$api->share($answered, 0, FormsScene::READER, ['submit']);
			$this->state($api, $answered, 1);
			$plan = $owner->tool('forms_delete_form', ['form_id' => $answered]);
			self::assertTrue($plan->ok(), $plan->describe());
			$this->state($api, $answered, 0);
			$api->api(FormsScene::READER, 'POST', "forms/$answered/submissions", ['answers' => [$question['id'] => ['Keep']]]);
			$this->state($api, $answered, 1);
			$denied = $owner->tool('forms_delete_form', ['form_id' => $answered, 'confirm' => true,
				'confirm_shared' => true, 'plan_state' => $plan->structured()['plan_state']]);
			self::assertFalse($denied->ok());
			self::assertStringContainsString('Archive the form', $denied->describe());
			self::assertSame(1, $api->api(FormsScene::OWNER, 'GET', "forms/$answered")['submissionCount']);
		} finally {
			foreach ($ids as $id) {
				$api->api(FormsScene::OWNER, 'DELETE', "forms/$id");
			}
			$policy->setGrant(FormsScene::OWNER, 'forms', 'delete', false);
			$policy->setGrant(FormsScene::EDITOR, 'forms', 'delete', false);
			$switch->restore();
		}
	}

	/** @return void Empty prefix folder and independent native upload reference both block deletion. */
	public function testFilesAtRiskAreNamedOnlyWithReadAccessAndSurvive(): void {
		$this->requirePin();
		$switch = ServiceSwitchFixture::open();
		$policy = Server::get(GrantPolicy::class);
		$api = new FormsApiScene();
		$root = Server::get(IRootFolder::class)->getUserFolder(FormsScene::OWNER);
		$mapper = Server::get(UploadedFileMapper::class);
		$filesRead = $policy->granted(FormsScene::OWNER, 'files', 'read');
		$id = null;
		$folder = $outside = null;
		try {
			$policy->setGrant(FormsScene::OWNER, 'forms', 'delete', true);
			$policy->setGrant(FormsScene::OWNER, 'files', 'read', true);
			$owner = new McpClient(LoginFactory::bearer(FormsScene::OWNER));
			$id = $api->form('FM-48h refuse Files effects');
			$this->state($api, $id, 2);
			$plan = $owner->tool('forms_delete_form', ['form_id' => $id]);
			self::assertTrue($plan->ok(), $plan->describe());
			try {
				$parent = $root->get('Forms');
			} catch (NotFoundException) {
				$parent = $root->newFolder('Forms');
			}
			self::assertInstanceOf(Folder::class, $parent);
			$folder = $parent->newFolder("$id - old title");
			$refused = $owner->tool('forms_delete_form', ['form_id' => $id, 'confirm' => true,
				'plan_state' => $plan->structured()['plan_state']]);
			self::assertFalse($refused->ok());
			self::assertStringContainsString("$id - old title", $refused->describe());
			self::assertTrue($parent->nodeExists("$id - old title"));
			$folder->delete();
			$folder = null;
			$basename = "fm-48h-upload-$id.txt";
			$outside = $root->newFile($basename, 'keep bytes');
			// Seed a registered upload that the owner moved outside Forms, without creating a submission.
			$upload = new UploadedFile();
			$upload->setFormId($id);
			$upload->setOriginalFileName('original.txt');
			$upload->setFileId($outside->getId());
			$upload->setCreated(time());
			$mapper->insert($upload);
			$refused = $owner->tool('forms_delete_form', ['form_id' => $id]);
			self::assertFalse($refused->ok());
			self::assertStringContainsString($basename, $refused->describe());
			$policy->setGrant(FormsScene::OWNER, 'files', 'read', false);
			$hidden = $owner->tool('forms_delete_form', ['form_id' => $id]);
			self::assertFalse($hidden->ok());
			self::assertStringContainsString('linked items in Files', $hidden->describe());
			self::assertStringNotContainsString($basename, $hidden->describe());
			self::assertSame('keep bytes', $outside->getContent());
			self::assertSame(0, $api->api(FormsScene::OWNER, 'GET', "forms/$id")['submissionCount']);
		} finally {
			if ($id !== null) {
				$mapper->deleteByFormId($id);
				$folder?->delete();
				$outside?->delete();
				$api->api(FormsScene::OWNER, 'DELETE', "forms/$id");
			}
			$policy->setGrant(FormsScene::OWNER, 'forms', 'delete', false);
			$policy->setGrant(FormsScene::OWNER, 'files', 'read', $filesRead);
			$switch->restore();
		}
	}

	private function requirePin(): void {
		if (getenv('MCP_IT_WITH_FORMS') !== '1' || getenv('MCP_IT_FORMS_VERSION') !== '5.5.2') {
			self::markTestSkipped('Requires pinned Forms 5.5.2.');
		}
	}

	private function state(FormsApiScene $api, int $id, int $state): void {
		$api->api(FormsScene::OWNER, 'PATCH', "forms/$id", ['keyValuePairs' => ['state' => $state]]);
	}
}
