<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Forms\Sharing;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCA\Mcp\Tests\Integration\Forms\Editing\EditAppSettings;
use OCA\Mcp\Tests\Integration\Forms\{FormsApiScene, FormsResultsScene, FormsScene};
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\{Http, LoginFactory, McpClient, ServiceSwitchFixture};
use OCP\Server;
use OCP\Share\{IManager, IShare};
use OCP\SystemTag\ISystemTagManager;
use PHPUnit\Framework\Attributes\Group;

/** Proves the admitted Forms ACL and its results effects over real OAuth and native OCS. */
#[Group('forms')]
final class McpFormSharesTest extends IntegrationTestCase {
	private ?ServiceSwitchFixture $service = null;

	protected function setUp(): void {
		parent::setUp();
		if (getenv('MCP_IT_WITH_FORMS') !== '1' || getenv('MCP_IT_FORMS_VERSION') !== '5.5.2') {
			self::markTestSkipped('Requires the pinned Forms 5.5.2 cell.');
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

	/** @return void Results access changes independently of other shares and is revoked on removal. */
	public function testNativeSharingLifecycle(): void {
		$this->withForm(function (FormsApiScene $api, int $id, McpClient $owner, McpClient $reader, McpClient $editor): void {
			$question = $api->api(FormsScene::OWNER, 'POST', "forms/$id/questions", ['type' => 'short', 'text' => 'Reply']);
			$file = $api->api(FormsScene::OWNER, 'POST', "forms/$id/questions", ['type' => 'file', 'text' => 'Attachment']);
			$upload = FormsResultsScene::upload($id, (int)$file['id']);
			$api->api(FormsScene::OWNER, 'POST', "forms/$id/submissions", ['answers' => [
				$question['id'] => ['Other person’s synthetic answer'], $file['id'] => [$upload],
			]]);
			[$mount, $child] = $this->uploadPaths($id);
			$other = $api->share($id, 0, FormsScene::EDITOR, ['submit', 'edit']);
			self::assertTrue($editor->tool('forms_list_shares', ['form_id' => $id])->isError());
			self::assertTrue($editor->tool('forms_share', ['form_id' => $id, 'recipient_type' => 'user', 'recipient_id' => FormsScene::READER,
				'permissions' => ['submit']])->isError());

			$share = $this->confirm($owner, 'forms_share', ['form_id' => $id, 'recipient_type' => 'user',
				'recipient_id' => FormsScene::READER, 'permissions' => ['submit']]);
			self::assertSame(['submit'], $share['permissions']);
			self::assertTrue($reader->tool('forms_read_form', ['form_id' => $id])->ok());
			self::assertTrue($reader->tool('forms_list_submissions', ['form_id' => $id])->isError());
			self::assertSame(404, $this->readerDav('PROPFIND', $mount)['status']);

			$updated = $this->confirm($owner, 'forms_update_share', ['form_id' => $id, 'share_id' => $share['shareId'],
				'permissions' => ['submit', 'edit', 'results']]);
			self::assertSame($share['shareId'], $updated['shareId']);
			$answer = $reader->tool('forms_list_submissions', ['form_id' => $id]);
			self::assertTrue($answer->ok(), $answer->describe());
			self::assertStringContainsString('Other person’s synthetic answer', $answer->text());
			$listed = $owner->tool('forms_list_shares', ['form_id' => $id])->json();
			$rows = array_column($listed['shares'], null, 'shareId');
			self::assertSame(['edit', 'submit'], $rows[$other['id']]['permissions']);
			self::assertSame(['edit', 'results', 'submit'], $rows[$share['shareId']]['permissions']);
			self::assertSame(207, $this->readerDav('PROPFIND', $mount)['status']);
			$download = $this->readerDav('GET', $child);
			self::assertSame(200, $download['status'], $download['body']);
			self::assertSame(FormsResultsScene::CONTENT, $download['body']);

			$this->reduceWithAnUnsharedUploadFolder($id, $share['shareId'], $owner, $mount, $child);
			$this->confirm($owner, 'forms_unshare', ['form_id' => $id, 'share_id' => $share['shareId']]);
			self::assertTrue($reader->tool('forms_read_form', ['form_id' => $id])->isError());
			self::assertTrue($reader->tool('forms_list_submissions', ['form_id' => $id])->isError());
			$remaining = $owner->tool('forms_list_shares', ['form_id' => $id])->json()['shares'];
			self::assertSame([(int)$other['id']], array_column($remaining, 'shareId'));
			self::assertSame(404, $this->readerDav('PROPFIND', $mount)['status']);
			self::assertSame(404, $this->readerDav('GET', $child)['status']);
		});
	}

	/** @return void A results-preserving reduction cannot restore a missing upload share against exclusion policy. */
	private function reduceWithAnUnsharedUploadFolder(int $id, int $shareId, McpClient $owner, string $mount, string $child): void {
		$paths = Server::get(\OCA\Forms\Helper\FilePathHelper::class);
		[$folder] = $paths->getAllFormFoldersById($id, FormsScene::OWNER);
		$manager = Server::get(IManager::class);
		$links = array_values(array_filter($manager->getSharesBy(FormsScene::OWNER, IShare::TYPE_USER, $folder, false, -1),
			static fn (IShare $share): bool => $share->getSharedWith() === FormsScene::READER));
		self::assertCount(1, $links);
		$manager->deleteShare($links[0]);
		self::assertSame(404, $this->readerDav('PROPFIND', $mount)['status']);

		$args = ['form_id' => $id, 'share_id' => $shareId, 'permissions' => ['submit', 'results']];
		$tags = Server::get(ISystemTagManager::class);
		$visibility = Server::get(VisibilityGuard::class);
		$oldTags = $visibility->getHiddenTagIds();
		$tag = $tags->createTag('fm48e-folder-gate-' . $id, true, true)->getId();
		try {
			$visibility->setHiddenTagIds([...$oldTags, $tag]);
			$denied = $owner->tool('forms_update_share', $args);
			self::assertTrue($denied->isError());
			self::assertStringContainsString('Excluded from MCP access', $denied->text());
			self::assertSame(404, $this->readerDav('PROPFIND', $mount)['status']);
		} finally {
			$visibility->setHiddenTagIds($oldTags);
			$tags->deleteTags([$tag]);
		}

		$reduced = $this->confirm($owner, 'forms_update_share', $args);
		self::assertSame($shareId, $reduced['shareId']);
		self::assertSame(['results', 'submit'], $reduced['permissions']);
		self::assertSame(207, $this->readerDav('PROPFIND', $mount)['status']);
		self::assertSame(FormsResultsScene::CONTENT, $this->readerDav('GET', $child)['body']);
	}

	/** @return void Native Forms administrator configuration gates instance access even for the owner. */
	public function testInstanceAccessRespectsFormsConfiguration(): void {
		$this->withForm(function (FormsApiScene $api, int $id, McpClient $owner): void {
			$settings = new EditAppSettings();
			$args = ['form_id' => $id, 'permit_all_users' => true, 'show_to_all_users' => false];
			try {
				$settings->set('forms', 'allowPermitAll', false);
				self::assertTrue($owner->tool('forms_set_instance_access', $args)->isError());
				self::assertFalse($api->api(FormsScene::OWNER, 'GET', "forms/$id")['access']['permitAllUsers']);
				$settings->set('forms', 'allowPermitAll', true);
				$access = $this->confirm($owner, 'forms_set_instance_access', $args);
				self::assertSame(['permitAllUsers' => true, 'showToAllUsers' => false], $access);
			} finally {
				$settings->restore();
			}
		});
	}

	/**
	 * @param int $formId Synthetic form whose native upload was just submitted.
	 * @return array{string,string} Folder mount path and exact child path as shared to the reader.
	 */
	private function uploadPaths(int $formId): array {
		$form = Server::get(\OCA\Forms\Db\FormMapper::class)->findById($formId);
		$folder = Server::get(\OCA\Forms\Helper\FilePathHelper::class)->getFormUploadedFilesFolderPath($form);
		$root = Server::get(\OCP\Files\IRootFolder::class)->getUserFolder(FormsScene::OWNER);
		$submission = Server::get(\OCA\Forms\Db\SubmissionMapper::class)->findByForm($formId, null, null, 1, 0)[0];
		$answers = Server::get(\OCA\Forms\Db\AnswerMapper::class)->findBySubmission($submission->getId());
		$fileIds = array_values(array_filter(array_map(static fn (object $answer) => $answer->getFileId(), $answers)));
		self::assertCount(1, $fileIds);
		$filePath = $root->getRelativePath($root->getById($fileIds[0])[0]->getPath());
		$mount = basename($folder);
		return [$mount, $mount . substr($filePath, strlen('/' . $folder))];
	}

	/**
	 * @param string $method Native WebDAV read verb.
	 * @param string $path Exact path in the reader's Files root.
	 * @return array Native authenticated WebDAV response.
	 */
	private function readerDav(string $method, string $path): array {
		$login = LoginFactory::basic(FormsScene::READER);
		$escapedPath = implode('/', array_map('rawurlencode', explode('/', $path)));
		return Http::request($method, Http::BASE . '/remote.php/dav/files/' . FormsScene::READER . '/' . $escapedPath,
			['Authorization: ' . $login->authorization(), 'Depth: 0']);
	}

	/** @return void Applies only fixture grants and restores state when the proof ends. */
	private function withForm(callable $run): void {
		$api = new FormsApiScene();
		$policy = Server::get(GrantPolicy::class);
		$id = $api->form('FM-48e sharing proof');
		try {
			foreach ([FormsScene::OWNER, FormsScene::EDITOR] as $actor) {
				$policy->setGrant($actor, 'forms', 'share', true);
			}
			$policy->setGrant(FormsScene::READER, 'forms', 'results', true);
			$run($api, $id, new McpClient(LoginFactory::bearer(FormsScene::OWNER)),
				new McpClient(LoginFactory::bearer(FormsScene::READER)), new McpClient(LoginFactory::bearer(FormsScene::EDITOR)));
		} finally {
			foreach ([FormsScene::OWNER, FormsScene::EDITOR] as $actor) {
				$policy->setGrant($actor, 'forms', 'share', false);
			}
			$api->api(FormsScene::OWNER, 'DELETE', "forms/$id");
		}
	}

	/** @return array Observed state after planning and confirming the same operation. */
	private function confirm(McpClient $client, string $tool, array $arguments): array {
		$preview = $client->tool($tool, $arguments);
		self::assertTrue($preview->ok(), $preview->describe());
		$plan = $preview->structured();
		$reply = $client->tool($tool, $arguments + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']]);
		self::assertTrue($reply->ok(), $reply->describe());
		$receipt = $reply->json();
		self::assertSame('applied', $receipt['status'], $reply->describe());
		return $receipt['observed'];
	}
}
