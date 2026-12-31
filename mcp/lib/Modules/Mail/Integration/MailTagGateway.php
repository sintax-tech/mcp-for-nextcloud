<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Modules\Mail\Presentation\{MailRows, MailTagMessages};
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCP\AppFramework\Db\DoesNotExistException;
use OCA\Mcp\Modules\Mail\MailUnavailableException;
use OCA\Mail\Db\TagMapper;
use Psr\Container\ContainerInterface;

/** The Mail UI's tag catalogue, Message-ID links and native keyword mutation; no parallel IMAP or SQL. */
final class MailTagGateway {
	/** @param MailServices $services Actor-aware native Mail service resolver. @param ContainerInterface $container Native tag mapper container. @param MailTagSession $session Checked native selection. */
	public function __construct(private MailServices $services, private ContainerInterface $container, private MailTagSession $session) {}

	/** @param MailServices $services Actor-aware Mail boundary. @param string $userId Actor. @param int $id Requested search tag. @return bool Only an existing tag owned by this actor may reach native search. */
	public static function ownsSearchTag(MailServices $services, string $userId, int $id): bool {
		try { $services->tagMapper($userId)->getTagForUser($id, $userId); return true; }
		catch (DoesNotExistException) { return false; }
	}

	/** @param string $userId Actor. @return list<array{id:int,name:string,imapLabel:string,color:string}> User-wide catalogue. */
	public function catalog(string $userId): array {
		return $this->rows($this->mapper($userId)->getAllTagsForUser($userId));
	}

	/** @param string $userId Actor. @param object $message Admitted native message. @return list<array{id:int,name:string,imapLabel:string,color:string}> Tags read back from Mail's Message-ID association. */
	public function read(string $userId, object $message): array {
		$byMessage = $this->mapper($userId)->getAllTagsForMessages([$message], $userId);
		return $this->rows($byMessage[(string)$message->getMessageId()] ?? []);
	}

	/** @param string $userId Actor. @param array{account:object,mailbox:object,message:object} $found Admitted objects. @param list<int> $add Existing ids to add. @param list<int> $remove Existing ids to remove. @return string Keyword outcome. One attempt per altered keyword on the checked selection. Mail 6 verifies the keywords before updating the cache. */
	public function apply(string $userId, array $found, array $add, array $remove): string {
		if ($add === [] && $remove === []) { return 'not_checked'; }
		$mapper = $this->mapper($userId);
		$tags = [];
		try {
			foreach ([...$add, ...$remove] as $id) { $tags[$id] = $mapper->getTagForUser($id, $userId); }
		} catch (DoesNotExistException) { throw new ToolFailure(MailTagMessages::notFound()); }
		if ($this->services->versionProfile()->forImap($found['account'])) {
			(new MailTagKeywordWriter($this->services))->apply($userId, $found, $mapper, $tags, $add, $remove);
			return 'verified';
		}
		$manager = $this->services->mailManager($userId);
		$keywordsSupported = false;
		$this->session->run($userId, $found, static function (object $client) use ($manager, $found, $tags, $add, $remove, &$keywordsSupported): void {
			$keywordsSupported = $manager->isPermflagsEnabled($client, $found['account'], (string)$found['mailbox']->getName());
			try {
				foreach ($remove as $id) { $manager->tagMessagesWithClient($client, $found['account'], $found['mailbox'], [$found['message']], $tags[$id], false); }
				foreach ($add as $id) { $manager->tagMessagesWithClient($client, $found['account'], $found['mailbox'], [$found['message']], $tags[$id], true); }
			} catch (\Throwable $error) { throw new MailTagWriteFailure('Native Mail tag attempt failed', 0, $error); }
		});
		return $keywordsSupported ? 'unverified' : 'unsupported';
	}

	/** @param string $userId Actor. @return object Native mapper, resolved only while Mail is enabled. @throws MailUnavailableException When the native service is unavailable. */
	private function mapper(string $userId): object {
		if (!$this->services->isEnabledFor($userId) || !class_exists(TagMapper::class)) { throw new MailUnavailableException(); }
		return $this->container->get(TagMapper::class);
	}

	/** @param list<object> $tags Native tags. @return list<array{id:int,name:string,imapLabel:string,color:string}> Stable, inert rows. */
	private function rows(array $tags): array {
		$out = array_map(static fn (object $tag): array => [
			'id' => (int)$tag->getId(), 'name' => MailRows::text((string)$tag->getDisplayName()),
			'imapLabel' => (string)$tag->getImapLabel(), 'color' => MailRows::mime((string)$tag->getColor()),
		], $tags);
		usort($out, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
		return $out;
	}
}
