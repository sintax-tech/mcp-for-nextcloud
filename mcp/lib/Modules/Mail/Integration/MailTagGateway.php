<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Modules\Mail\Presentation\MailRows;
use OCA\Mcp\Modules\Mail\MailUnavailableException;
use OCA\Mail\Db\TagMapper;
use Psr\Container\ContainerInterface;

/** The Mail UI's tag catalogue, Message-ID links and native keyword mutation; no parallel IMAP or SQL. */
final class MailTagGateway {
	/** @param MailServices $services Actor-aware native Mail service resolver. @param ContainerInterface $container Native tag mapper container. */
	public function __construct(private MailServices $services, private ContainerInterface $container) {}

	/** @param string $userId Actor. @return list<array{id:int,name:string,imapLabel:string,color:string}> User-wide catalogue. */
	public function catalog(string $userId): array {
		return $this->rows($this->mapper($userId)->getAllTagsForUser($userId));
	}

	/** @param string $userId Actor. @param object $message Admitted native message. @return list<array{id:int,name:string,imapLabel:string,color:string}> Tags read back from Mail's Message-ID association. */
	public function read(string $userId, object $message): array {
		$byMessage = $this->mapper($userId)->getAllTagsForMessages([$message], $userId);
		return $this->rows($byMessage[(string)$message->getMessageId()] ?? []);
	}

	/** @param string $userId Actor. @param array{account:object,mailbox:object,message:object} $found Admitted objects. @param int $id Existing tag id. @param bool $add Add rather than remove. @return void One native attempt, no rollback. */
	public function apply(string $userId, array $found, int $id, bool $add): void {
		$tag = $this->mapper($userId)->getTagForUser($id, $userId);
		$this->services->mailManager($userId)->tagMessage($found['account'], (string)$found['mailbox']->getName(), $found['message'], $tag, $add);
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
			'imapLabel' => MailRows::text((string)$tag->getImapLabel()), 'color' => MailRows::text((string)$tag->getColor()),
		], $tags);
		usort($out, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
		return $out;
	}
}
