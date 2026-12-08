<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Files;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCA\Mcp\Tests\Integration\Support\OAuthFilesScopeRefusal;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCP\Files\IRootFolder;
use OCP\Server;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;

/** Real HTTP consent/PKCE proves both directions of files_set_tag without changing content or unrelated tags. */
final class TagOAuthHttpTest extends OAuthAccountTestCase {
	/** @var list<ISystemTag> Tags owned by this scene, removed even on assertion failure. */
	private array $tags = [];

	/** @return void Remove only fixture taxonomy before deleting the disposable OAuth actor. */
	protected function tearDown(): void {
		try {
			if ($this->tags !== []) {
				Server::get(ISystemTagManager::class)->deleteTags(array_map(static fn (ISystemTag $tag): string => $tag->getId(), $this->tags));
			}
		} finally {
			parent::tearDown();
		}
	}

	/** @return void Each assignment and removal needs its own preview and current grant, with native readback. */
	public function testOAuthAssignAndRemovePreserveTheOtherRelationAndBytes(): void {
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			Server::get(GrantPolicy::class)->setGrant($this->uid, 'files', 'read', true);
			$manager = Server::get(ISystemTagManager::class);
			foreach (['toggle', 'preserve', 'invisible'] as $kind) {
				$this->tags[] = $manager->createTag('q3-' . $kind . '-' . $this->uid, $kind !== 'invisible', $kind !== 'invisible');
			}
			[$toggle, $preserve, $invisible] = $this->tags;
			$file = Server::get(IRootFolder::class)->getUserFolder($this->uid)->newFile('tagged.txt', 'Q3 original bytes');
			$id = (string)$file->getId();
			$mapper = Server::get(ISystemTagObjectMapper::class);
			$mapper->assignTags($id, 'files', [$preserve->getId()]);
			$snapshot = static function () use ($mapper, $id, $file): array {
				$tags = $mapper->getTagIdsForObjects([$id], 'files')[$id] ?? [];
				sort($tags);
				return ['tags' => $tags, 'bytes' => $file->getContent()];
			};
			$lifecycle = new OAuthWriteLifecycle($this->uid, $client);
			foreach ([true, false] as $assigned) {
				OAuthFilesScopeRefusal::check($client, 'files_set_tag', ['path' => '/tagged.txt', 'tag_id' => $toggle->getId(), 'assigned' => $assigned],
					['path' => '/q3-scope-missing/tagged.txt', 'tag_id' => $toggle->getId(), 'assigned' => $assigned], 'tags', $snapshot);
				$done = $lifecycle->confirm('files_set_tag', ['path' => '/tagged.txt', 'tag_id' => $toggle->getId(), 'assigned' => $assigned],
					'files', 'tags', $snapshot);
				self::assertSame($assigned, $mapper->haveTag([$id], 'files', $toggle->getId()));
				self::assertTrue($mapper->haveTag([$id], 'files', $preserve->getId()));
				$expected = $assigned ? [$toggle->getId(), $preserve->getId()] : [$preserve->getId()];
				sort($expected);
				self::assertSame($expected, $snapshot()['tags']);
				self::assertTrue($done->json()['changed']);
				self::assertSame('Q3 original bytes', $file->getContent());
			}
			Server::get(GrantPolicy::class)->setGrant($this->uid, 'files', 'tags', true);
			$before = $snapshot();
			$hidden = $client->tool('files_set_tag', ['path' => '/tagged.txt', 'tag_id' => $invisible->getId(), 'assigned' => true, 'confirm' => true]);
			$missing = $client->tool('files_set_tag', ['path' => '/tagged.txt', 'tag' => 'missing-' . $this->uid, 'assigned' => true, 'confirm' => true]);
			OAuthRefusal::tool($hidden);
			self::assertSame($missing->fingerprint(), $hidden->fingerprint());
			self::assertSame($before, $snapshot());
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$session->close($failure);
		}
	}
}
