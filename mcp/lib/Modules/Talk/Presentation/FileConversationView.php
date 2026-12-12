<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Presentation;

use OCA\Mcp\Platform\Text\VisibleText;

use OCA\Mcp\Modules\Talk\Locating\FileConversation;
use OCA\Mcp\Modules\Talk\Locating\FileTarget;
use OCP\IURLGenerator;
use Throwable;

/**
 * The answer of talk_resolve_file_conversation: the file, and its conversation only when the actor may read it.
 *
 * Without a readable conversation the answer is status "none" with conversation null, whether the file has no room,
 * a room the actor does not take part in or a room its lobby bars: no token, name or link of such a room is shown.
 */
final class FileConversationView {
	/** Talk's own route to a conversation, the one its notifications link to (spreed 24/25 Notifier.php:246). */
	private const ROOM_ROUTE = 'spreed.Page.showCall';

	/**
	 * @param IURLGenerator $urls the absolute URL of the conversation on this instance
	 */
	public function __construct(private IURLGenerator $urls) {
	}

	/**
	 * @param FileTarget $file the file, every alias already admitted
	 * @param FileConversation|null $found its readable conversation, or null
	 * @return array{status:string, file:array{fileId:int, name:string, path:string}, conversation:array{token:string, displayName:string, link:?string, access:array{read:bool, write:bool}}|null}
	 */
	public function result(FileTarget $file, ?FileConversation $found): array {
		if ($found === null) {
			return ['status' => 'none', 'file' => $file->toArray(), 'conversation' => null];
		}
		$token = $found->conversation->token();
		return [
			'status' => 'found',
			'file' => $file->toArray(),
			'conversation' => [
				'token' => $token,
				'displayName' => VisibleText::markControls($found->conversation->displayName()),
				'link' => $this->link($token),
				'access' => ['read' => true, 'write' => $found->writable],
			],
		];
	}

	/**
	 * @param string $token conversation token
	 * @return string|null the native conversation URL, or null when the instance cannot build it
	 */
	private function link(string $token): ?string {
		try {
			return $this->urls->linkToRouteAbsolute(self::ROOM_ROUTE, ['token' => $token]);
		} catch (Throwable) {
			return null;
		}
	}
}
