<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Files;

use DateTime;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCA\Mcp\Tests\Integration\Support\OAuthFilesScopeRefusal;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCP\Comments\ICommentsManager;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;

/** Real consent/PKCE proves one comment by the authenticated actor, including its marker and the mention's notification. */
final class CommentOAuthHttpTest extends OAuthAccountTestCase {
	/** @var string|null Object whose comments are owned by this scene. */
	private ?string $object = null;
	/** @var IUser|null Separate disposable mention recipient and foreign file owner. */
	private ?IUser $other = null;

	/** @return void Remove only this scene's comments and recipient, then its OAuth actor. */
	protected function tearDown(): void {
		try {
			if ($this->object !== null) {
				Server::get(ICommentsManager::class)->deleteCommentsAtObject('files', $this->object);
			}
		} finally {
			try {
				$this->other?->delete();
			} finally {
				parent::tearDown();
			}
		}
	}

	/** @return void Refused calls and preview preserve rows, markers and inbox; the confirmation adds exactly one comment. */
	public function testOAuthCommentHasOneAuthorAndOneMentionEffect(): void {
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			Server::get(GrantPolicy::class)->setGrant($this->uid, 'files', 'read', true);
			$this->other = Server::get(IUserManager::class)->createUser('mcp-it-q3-mention-' . bin2hex(random_bytes(5)), bin2hex(random_bytes(24))) ?: null;
			self::assertInstanceOf(IUser::class, $this->other);
			$roots = Server::get(IRootFolder::class);
			$file = $roots->getUserFolder($this->uid)->newFile('comment.txt', 'Q3 unchanged file');
			$foreign = $roots->getUserFolder($this->other->getUID())->newFile('foreign.txt', 'Q3 foreign bytes');
			$this->object = (string)$file->getId();
			$comments = Server::get(ICommentsManager::class);
			$comments->setReadMark('files', $this->object, new DateTime('2026-01-01 00:00:00'), $this->user);
			$comments->setReadMark('files', $this->object, new DateTime('2026-01-01 00:00:00'), $this->other);
			$authorMarker = $comments->getReadMark('files', $this->object, $this->user)?->getTimestamp();
			$otherMarker = $comments->getReadMark('files', $this->object, $this->other)?->getTimestamp();
			self::assertNotNull($otherMarker);
			$beforeNotifications = $this->notifications();
			$text = 'OAuth Q3 review, @' . $this->other->getUID();
			OAuthFilesScopeRefusal::check($client, 'files_add_comment', ['path' => '/comment.txt', 'text' => $text],
				['path' => '/q3-scope-missing/comment.txt', 'text' => $text], 'comments', fn (): array => $this->snapshot());
			$done = (new OAuthWriteLifecycle($this->uid, $client))->confirm('files_add_comment',
				['path' => '/comment.txt', 'text' => $text], 'files', 'comments', fn (): array => $this->snapshot());
			$stored = $comments->getForObject('files', $this->object);
			self::assertCount(1, $stored);
			self::assertSame([$this->uid, $text, 'comment'], [$stored[0]->getActorId(), $stored[0]->getMessage(), $stored[0]->getVerb()]);
			self::assertSame($stored[0]->getId(), $done->json()['comment']['id']);
			self::assertNotNull($comments->getReadMark('files', $this->object, $this->user));
			self::assertNotSame($authorMarker, $comments->getReadMark('files', $this->object, $this->user)?->getTimestamp());
			self::assertSame($otherMarker, $comments->getReadMark('files', $this->object, $this->other)?->getTimestamp());
			self::assertCount(count($beforeNotifications) + 1, $this->notifications());
			self::assertSame('Q3 unchanged file', $file->getContent());
			Server::get(GrantPolicy::class)->setGrant($this->uid, 'files', 'comments', true);
			$before = $this->snapshot();
			$unknown = $client->tool('files_add_comment', ['path' => '/comment.txt', 'text' => 'Hi @missing-' . $this->uid]);
			OAuthRefusal::tool($unknown);
			$refused = $client->tool('files_add_comment', ['path' => '/../' . $this->other->getUID() . '/files/foreign.txt', 'text' => 'refused']);
			$missing = $client->tool('files_add_comment', ['path' => '/missing.txt', 'text' => 'refused']);
			OAuthRefusal::rpc($refused, -32602);
			// Traversal is invalid input, rejected before storage; it need not use the missing-resource envelope.
			$rule = 'must stay inside your folder: no parent (..) segments or control characters';
			self::assertTrue(($refused->body['error'] ?? null) === ['code' => -32602, 'message' => 'path: ' . $rule,
				'data' => ['field' => 'path', 'rule' => $rule]], 'Traversal exposes only the fixed argument-validation rule');
			self::assertSame([], $refused->result());
			foreach ([$this->other->getUID(), 'foreign.txt', 'Q3 foreign bytes'] as $private) {
				self::assertFalse(str_contains($refused->raw, $private), 'Traversal refusal must not expose foreign metadata or bytes');
			}
			OAuthRefusal::tool($missing, 'An absent path remains a tool-level refusal');
			self::assertSame($before, $this->snapshot());
			self::assertSame('Q3 unchanged file', $file->getContent());
			self::assertSame([], $comments->getForObject('files', (string)$foreign->getId()));
			self::assertSame('Q3 foreign bytes', $foreign->getContent());
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$session->close($failure);
		}
	}

	/** @return array<string,mixed> Native comments, both read markers and the mention recipient's inbox. */
	private function snapshot(): array {
		$comments = Server::get(ICommentsManager::class);
		return [
			'comments' => array_map(static fn ($comment): array => [$comment->getId(), $comment->getActorId(), $comment->getMessage()], $comments->getForObject('files', $this->object)),
			'authorMarker' => $comments->getReadMark('files', $this->object, $this->user)?->getTimestamp(),
			'otherMarker' => $comments->getReadMark('files', $this->object, $this->other)?->getTimestamp(),
			'notifications' => $this->notifications(),
		];
	}

	/** @return list<array<string,mixed>> Native notification rows for this fixture's mention and file only. */
	private function notifications(): array {
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->select('*')->from('notifications')->where($query->expr()->eq('user', $query->createNamedParameter($this->other->getUID())))
			->andWhere($query->expr()->eq('app', $query->createNamedParameter('comments')))
			->andWhere($query->expr()->eq('subject', $query->createNamedParameter('mention')))
			->andWhere($query->expr()->like('subject_parameters', $query->createNamedParameter('%' . $this->object . '%')))->orderBy('notification_id');
		$result = $query->executeQuery();
		try {
			return $result->fetchAllAssociative();
		} finally {
			$result->closeCursor();
		}
	}
}
