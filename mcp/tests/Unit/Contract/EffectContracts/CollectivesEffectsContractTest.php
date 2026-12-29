<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use OCA\Mcp\Access\FileTypes\{FileTypeGuard, FileWritePolicy};
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Collectives\Integration\PageAttachments;
use OCA\Mcp\Platform\FileAccess\{ActorRoot, AttachmentFiles, CommonMessages, LockAwareWrite, NewFileDestination};
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Modules\Collectives\Integration\CollectivesCapabilities;
use OCA\Mcp\Modules\Collectives\Integration\FoundingCapabilities;
use OCA\Mcp\Modules\Collectives\Integration\TeamsCapabilities;
use OCA\Mcp\Tests\Unit\Contract\Oracle\CriticalFlow;
use OCA\Mcp\Tests\Unit\Contract\Oracle\EffectsGate;
use OCA\Mcp\Tests\Unit\Contract\Oracle\FlowRunner;
use OCA\Mcp\Tests\Unit\Modules\Collectives\AttachmentRig;
use OCA\Mcp\Tests\Unit\Modules\Collectives\CollectivesRig;
use OCA\Mcp\Tests\Unit\Modules\Collectives\CollectivesScene;
use OCA\Mcp\Tests\Unit\Modules\Collectives\TeamsScene;
use OCP\App\IAppManager;
use OCP\Files\IFilenameValidator;
use OCP\{IAppConfig, IConfig, IDBConnection, IUser, IUserSession};
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Effect contracts of the Collectives writes (#22): each one frozen through the endpoint with the native Collectives
 * doubles as the observable effect (the files of the collective and every subpage order), behind the real admission,
 * which reads the gate's GrantPolicy.
 */
final class CollectivesEffectsContractTest extends TestCase {
	private EffectsGate $gate;
	private CollectivesRig $rig;

	/** @return void the scene, the module over the gate's policy and the collectives.native and collectives.founding probes */
	protected function setUp(): void {
		$this->gate = new EffectsGate($this);
		$this->rig = new CollectivesRig($this);
		$this->rig->realPolicy = $this->gate->policy();
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getAppVersion')->willReturnCallback(static fn (string $app): string => $app === 'circles' ? '35.0.0' : '4.7.1');
		$apps->method('isEnabledForAnyone')->willReturn(true);
		$logger = $this->createMock(LoggerInterface::class);
		$native = new CollectivesCapabilities($apps, 35, static fn (): bool => true);
		$this->gate->serve(fn (): array => [$this->rig->module()], static fn (): CapabilityRegistry => new CapabilityRegistry([$native,
			new FoundingCapabilities($apps, $native, 35, static fn (): bool => true), new TeamsCapabilities($apps, $native, 35, static fn (): bool => true)], $logger));
	}

	/** @return array{files: array<string, array{id:int, content:string}>, orders: array<int, list<int>>, calls: list<string>} what Collectives holds */
	private function state(): array {
		$files = [];
		foreach (CollectivesScene::$tree->nodes as $path => $node) {
			if ($node['type'] === 'file' && str_starts_with($path, CollectivesScene::ROOT . '/')) {
				$files[substr($path, strlen(CollectivesScene::ROOT) + 1)] = ['id' => $node['id'], 'content' => $node['content']];
			}
		}
		ksort($files);
		return ['files' => $files, 'orders' => CollectivesScene::$orders, 'calls' => array_values(array_filter(CollectivesScene::$calls,
			static fn (string $call): bool => in_array($call, ['create', 'move'], true)))];
	}

	/** @return array{collectives: array<int, array<string, mixed>>, teams: array<string, array<string, mixed>>, folders: array<int, array<string, mixed>>, calls: list<string>} what Collectives and Teams hold */
	private function founded(): array {
		return ['collectives' => CollectivesScene::$collectives, 'teams' => TeamsScene::$teams, 'folders' => TeamsScene::$folders,
			'calls' => array_values(array_filter(TeamsScene::$calls, static fn (string $call): bool => str_starts_with($call, 'createCollective')))];
	}

	/** @return void collectives_create_collective: plan, strict confirm, effect (a team, a collective, its folder) and every refusal */
	public function testCreatingACollective(): void {
		$flow = (new CriticalFlow('create-collective', 'collectives_create_collective', 'collectives', 'collective.create',
			// After the effect the name is taken: later steps plan a name nobody uses yet.
			static fn (): array => ['name' => 'Projetos ' . count(CollectivesScene::$collectives), 'emoji' => '📘'], fn (): array => $this->founded()))
			->withoutPlanChanged('The plan binds the name and emoji only: a name taken after the plan is refused before the call, and a team '
				. 'adopted in the race is reported by the receipt (C04 C1/D6); both are frozen in CollectivesFoundingTest.')
			->withoutVisibility('A new collective has no file to hide yet; the names it is checked against are those Collectives and Teams list for the actor.');
		(new FlowRunner($this, $this->gate, 'collectives'))->run($flow);
	}

	/** @return array{members: list<array<string, mixed>>, calls: list<string>} the team of collective 7 and the member writes Teams received */
	private function team(): array {
		return ['members' => TeamsScene::$entries['circle-secret'], 'calls' => array_values(array_filter(TeamsScene::$calls,
			static fn (string $call): bool => (bool)preg_match('/^(addMember|levelMember|removeMember):/', $call)))];
	}

	/** @param list<string> $ids accounts @return string the first one that has no membership in collective 7 yet */
	private static function newcomer(array $ids): string {
		$present = array_column(TeamsScene::$entries['circle-secret'], 'userId');
		return array_values(array_diff($ids, $present))[0];
	}

	/** @return void collectives_add_member: plan, strict confirm, PlanChanged when the team starts requiring invitations, effect and refusals */
	public function testAddingAMember(): void {
		$flow = (new CriticalFlow('add-member', 'collectives_add_member', 'collectives', 'members',
			// After the effect the account is a member: later steps plan another newcomer.
			static fn (): array => ['collective_id' => 7, 'type' => 'user', 'id' => self::newcomer(['gina', 'hank', 'ivy', 'jack', 'kim'])], fn (): array => $this->team()))
			->changing(static function (): void {
				TeamsScene::$teams['circle-secret']['config'] = 32;
			})
			->withoutVisibility('Members are accounts and groups, not Files nodes; Teams decides who sees the team.');
		(new FlowRunner($this, $this->gate, 'collectives'))->run($flow);
	}

	/** @return void collectives_set_member_level: plan, strict confirm, PlanChanged when the member's level changed, effect and refusals */
	public function testChangingAMemberLevel(): void {
		$flow = (new CriticalFlow('set-member-level', 'collectives_set_member_level', 'collectives', 'members',
			// Every step asks for a level carol does not have yet, so each plan is a real change.
			static fn (): array => ['collective_id' => 7, 'member_id' => 'm-carol', 'level' => TeamsScene::$entries['circle-secret'][2]['level'] === 4 ? 'member' : 'moderator'],
			fn (): array => $this->team()))
			->changing(static function (): void {
				TeamsScene::$entries['circle-secret'][2]['level'] = 8;
			})
			->withoutVisibility('Members are accounts and groups, not Files nodes; Teams decides who sees the team.');
		(new FlowRunner($this, $this->gate, 'collectives'))->run($flow);
	}

	/** @return void collectives_remove_member: plan, strict confirm, PlanChanged when the member changed, effect and refusals */
	public function testRemovingAMember(): void {
		$flow = (new CriticalFlow('remove-member', 'collectives_remove_member', 'collectives', 'members',
			// After the effect the member is gone: later steps plan the next one still there.
			static fn (): array => ['collective_id' => 7, 'member_id' => array_values(array_intersect(['m-staff', 'm-carol', 'm-dave', 'm-erin'],
				array_column(TeamsScene::$entries['circle-secret'], 'id')))[0]], fn (): array => $this->team()))
			->changing(static function (): void {
				foreach (TeamsScene::$entries['circle-secret'] as &$entry) {
					if ($entry['id'] === 'm-staff') {
						$entry['level'] = 4;
					}
				}
			})
			->withoutVisibility('Members are accounts and groups, not Files nodes; Teams decides who sees the team.');
		(new FlowRunner($this, $this->gate, 'collectives'))->run($flow);
	}

	/** @return void collectives_create under a leaf: plan, strict confirm, PlanChanged, effect and every refusal */
	public function testCreatingAPage(): void {
		$guide = CollectivesScene::$ids['Guide.md'];
		$flow = (new CriticalFlow('create', 'collectives_create', 'collectives', 'create',
			['collective_id' => 7, 'parent_id' => $guide, 'title' => 'Setup'], fn (): array => $this->state()))
			// Somebody adds a subpage to the same parent between the plan and the confirmation: the leaf is now a folder.
			->changing(static function () use ($guide): void {
				$nodes = &CollectivesScene::$tree->nodes;
				CollectivesScene::$tree->addFolder(CollectivesScene::ROOT . '/Guide');
				$nodes[CollectivesScene::ROOT . '/Guide/Readme.md'] = $nodes[CollectivesScene::ROOT . '/Guide.md'];
				unset($nodes[CollectivesScene::ROOT . '/Guide.md']);
				CollectivesScene::$orders[$guide] = [CollectivesScene::$tree->addFile(CollectivesScene::ROOT . '/Guide/Other.md', '', 'text/markdown')];
			})
			->hiding(fn () => $this->rig->hidden = [$guide], fn () => $this->rig->hidden = []);
		(new FlowRunner($this, $this->gate, 'collectives'))->run($flow);
	}

	/** @return void collectives_move of a leaf under another parent: plan, strict confirm, PlanChanged, effect and refusals */
	public function testMovingAPage(): void {
		$guide = CollectivesScene::$ids['Guide.md'];
		$team = CollectivesScene::$ids['Team/Readme.md'];
		$flow = (new CriticalFlow('move', 'collectives_move', 'collectives', 'move',
			// After the effect the page is under Team: later steps move it back, so their plan is still a real move.
			static fn (): array => ['collective_id' => 7, 'page_id' => $guide, 'index' => 0, 'parent_id' => isset(CollectivesScene::$tree->nodes[CollectivesScene::ROOT . '/Team/Guide.md'])
				? CollectivesScene::$ids['Readme.md'] : $team], fn (): array => $this->state()))
			// A subpage appears under the destination between the plan and the confirmation: the position meant another place.
			->changing(static function (): void {
				CollectivesScene::$tree->addFile(CollectivesScene::ROOT . '/Team/Late.md', '', 'text/markdown');
			})
			->hiding(fn () => $this->rig->hidden = [$team], fn () => $this->rig->hidden = []);
		(new FlowRunner($this, $this->gate, 'collectives'))->run($flow);
	}

	/** @return void collectives_edit by append: plan with diff and etag, strict confirm, PlanChanged, effect and refusals */
	public function testEditingAPage(): void {
		$guide = CollectivesScene::$ids['Guide.md'];
		$flow = (new CriticalFlow('edit-append', 'collectives_edit', 'collectives', 'edit',
			['collective_id' => 7, 'page_id' => $guide, 'append' => 'More'], fn (): array => $this->state()))
			// Same etag, other bytes: only the plan state can tell.
			->changing(static function (): void {
				CollectivesScene::$tree->nodes[CollectivesScene::ROOT . '/Guide.md']['content'] = "Guide text, edited elsewhere\n";
			})
			->confirmingWith(static fn (mixed $plan, array $arguments): array => $arguments + ['confirm' => true,
				'etag' => $plan->result->structuredContent->etag, 'plan_state' => $plan->result->structuredContent->plan_state])
			->hiding(fn () => $this->rig->hidden = [$guide], fn () => $this->rig->hidden = []);
		(new FlowRunner($this, $this->gate, 'collectives'))->run($flow);
	}

	/** @return void signature, confirm, scope, no side effect before confirmation, native copy and read-back */
	public function testAttachingAFile(): void {
		$tree = CollectivesScene::$tree;
		$guide = CollectivesScene::$ids['Guide.md'];
		$source = $tree->root . '/sample.png';
		$sourceId = $tree->addFile($source, 'image', 'image/png');
		$hidden = false;
		$files = $this->createMock(AttachmentFiles::class);
		$files->method('inspect')->willReturnCallback(static function () use ($tree, $source, $sourceId, &$hidden): array {
			if ($hidden) {
				throw new ToolFailure(CommonMessages::notFound());
			}
			$node = $tree->nodes[$source];
			return [['path' => '/sample.png', 'name' => 'sample.png', 'size' => strlen($node['content']), 'id' => $sourceId, 'etag' => $node['etag']]];
		});
		$files->method('contents')->willReturnCallback(static fn (): array => [$tree->nodes[$source]['content']]);

		$uncertain = false;
		$sink = $this->createMock(NewFileDestination::class);
		$sink->method('create')->willReturnCallback(static function (string $uid, string $path, string $bytes, bool $shared, int $parent) use ($tree, &$uncertain): array {
			if ($uncertain) {
				return ['verified' => false, 'path' => $path, 'message' => 'Check the partial attachment.'];
			}
			$absolute = $tree->root . $path;
			self::assertSame($tree->nodes[dirname($absolute)]['id'], $parent);
			self::assertArrayNotHasKey($absolute, $tree->nodes);
			$id = $tree->addFile($absolute, $bytes, 'image/png');
			return ['verified' => true, 'fileId' => $id, 'etag' => $tree->nodes[$absolute]['etag']];
		});
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueBool')->with('filelocking.enabled', true)->willReturn(true);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$types = new FileTypeGuard(new FileWritePolicy($this->createMock(IAppConfig::class), $this->createMock(IDBConnection::class)));
		$excludedId = null;
		$visibility = $this->createMock(FilesAccessGuard::class);
		$visibility->method('assertVisible')->willReturnCallback(static function (\OCP\Files\Node $node) use (&$excludedId): void {
			if ($node->getId() === $excludedId) {
				throw new ToolFailure(CommonMessages::notFound());
			}
		});
		$tree->mountPath = CollectivesScene::ROOT;
		$this->rig->bind(AttachmentFiles::class, $files);
		$this->rig->bind(PageAttachments::class, new PageAttachments(new ActorRoot($tree->filesystemRoot(), $session),
			$visibility, $types, $this->createMock(IFilenameValidator::class), $sink,
			$config, $tree->locking, $this->createMock(LockAwareWrite::class)));

		$guidePath = CollectivesScene::ROOT . '/Guide.md';
		$args = static fn (): array => ['collective_id' => 7, 'page_id' => $guide, 'source_path' => '/sample.png',
			'name' => isset($tree->nodes[CollectivesScene::ROOT . '/.attachments.' . $guide . '/sample.png']) ? 'second.png' : 'sample.png'];
		$tree->nodes[$guidePath]['updateable'] = false;
		$denied = $this->gate->call('collectives_attach_file', $args());
		$missing = $this->gate->call('collectives_attach_file', array_replace($args(), ['page_id' => 99999]));
		$this->assertEquals($missing, $denied);
		$tree->nodes[$guidePath]['updateable'] = true;

		$mount = CollectivesScene::ROOT;
		$tree->nodes[$mount]['permissions'] = \OCP\Constants::PERMISSION_ALL & ~\OCP\Constants::PERMISSION_CREATE;
		$denied = $this->gate->call('collectives_attach_file', $args());
		$this->assertTrue($denied['body']->result->isError ?? false);
		$this->assertSame('Nextcloud does not allow creating an attachment in this page’s folder.',
			$denied['body']->result->content[0]->text);
		$this->assertArrayNotHasKey($mount . '/.attachments.' . $guide, $tree->nodes);
		unset($tree->nodes[$mount]['permissions']);

		$flow = (new CriticalFlow('attach-file', 'collectives_attach_file', 'collectives', 'edit', $args,
			fn (): array => $this->state() + ['source' => $tree->nodes[$source]]))
			->changing(static function () use ($tree, $source): void {
				$tree->nodes[$source]['etag'] = 'changed';
				$tree->nodes[$source]['content'] = 'replacement image';
			})
			->hiding(static function () use (&$hidden): void {
				$hidden = true;
			}, static function () use (&$hidden): void {
				$hidden = false;
			});
		(new FlowRunner($this, $this->gate, 'collectives'))->run($flow);

		$unchanged = $tree->nodes;
		foreach (['../x.png', 'a/b.png', 'a\\b.png', '.png', "a\u{200B}.png", "a\u{202E}.png", "a\xff.png"] as $name) {
			try {
				$this->rig->module()->preview('collectives_attach_file', array_replace($args(), ['name' => $name]), 'alice');
				$this->fail('An invalid name was accepted');
			} catch (\OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException $e) {
				$this->assertStringContainsString('name', $e->getMessage());
			}
		}
		$directory = $mount . '/.attachments.' . $guide;
		foreach ([$guidePath, $mount, $directory] as $path) {
			$excludedId = $tree->nodes[$path]['id'];
			$this->assertEquals($missing, $this->gate->call('collectives_attach_file', $args()));
		}
		$excludedId = null;
		$this->assertSame($unchanged, $tree->nodes);
		$uncertain = true;
		$plan = $this->gate->call('collectives_attach_file', $args())['body']->result->structuredContent;
		$reply = $this->gate->call('collectives_attach_file', $args() + ['confirm' => true, 'plan_state' => $plan->plan_state]);
		$receipt = json_decode($reply['body']->result->content[0]->text, true, 512, JSON_THROW_ON_ERROR);
		$this->assertSame(['status' => 'uncertain', 'verified' => false,
			'path' => substr($directory, strlen($tree->root)) . '/second.png', 'message' => 'Check the partial attachment.'], $receipt);
	}

	/** @return void a list of attachments: plan, strict confirm, PlanChanged when a source changed, ordered copies and every refusal */
	public function testAttachingAListOfFiles(): void {
		$tree = CollectivesScene::$tree;
		$ports = new AttachmentRig($this, $this->rig);
		$files = $ports->photos(2);
		$guide = CollectivesScene::$ids['Guide.md'];
		$first = $tree->root . '/Photos/photo-1.png';
		$flow = (new CriticalFlow('attach-files', 'collectives_attach_files', 'collectives', 'edit',
			// After the effect the names are taken: later steps ask for other ones.
			static fn (): array => ['collective_id' => 7, 'page_id' => $guide, 'files' => isset($tree->nodes[CollectivesScene::ROOT . '/.attachments.' . $guide . '/photo-1.png'])
				? [$files[0] + ['name' => 'again-1.png'], $files[1] + ['name' => 'again-2.png']] : $files],
			fn (): array => $this->state() + ['source' => $tree->nodes[$first]]))
			->changing(static function () use ($tree, $first): void {
				$tree->nodes[$first]['etag'] = 'changed';
				$tree->nodes[$first]['content'] = 'replacement image';
			})
			->hiding(static fn () => $ports->unreadable = ['/Photos/photo-1.png'], static fn () => $ports->unreadable = []);
		(new FlowRunner($this, $this->gate, 'collectives'))->run($flow);
	}
}
