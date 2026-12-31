<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Confirmation;

use OCA\Mcp\Access\References\ReadableCalendarEvent;
use OCA\Mcp\Access\References\ReadableDeckCard;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Activity\ActivityTarget;
use OCA\Mcp\Mcp\Resources\NoteResource;
use OCA\Mcp\Mcp\Tools\Discovery\ToolAccess;
use OCA\Mcp\Platform\FileAccess\ActorRoot;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCP\Files\File;
use OCP\IURLGenerator;

/** Opens only a current, readable native item selected from the confirmed tool's own receipt. */
final class WriteReceiptLinks {
	/** Tools with a single surviving file, event, card or note as their primary effect. */
	private const MODULES = [
		'files_create' => 'files', 'files_edit' => 'files', 'files_replace' => 'files',
		'files_import_attachment' => 'files', 'files_replace_with_attachment' => 'files',
		'files_upload_base64' => 'files', 'files_replace_base64' => 'files',
		'files_copy' => 'files', 'files_move' => 'files', 'files_version_restore' => 'files',
		'files_office_docx_replace' => 'files', 'files_office_pptx_replace' => 'files', 'files_office_xlsx_set_cells' => 'files',
		'calendar_create_event' => 'calendar', 'calendar_update_event' => 'calendar',
		'calendar_move_event' => 'calendar', 'calendar_transfer_event' => 'calendar',
		'deck_create_card' => 'deck', 'deck_edit_card' => 'deck', 'deck_move_card' => 'deck',
		'deck_clone_card' => 'deck', 'deck_edit_card_labels' => 'deck',
		'deck_set_card_archived' => 'deck', 'deck_set_card_done' => 'deck',
		'notes_create' => 'notes', 'notes_edit' => 'notes', 'notes_move' => 'notes',
	];

	/**
	 * @param IURLGenerator $urls absolute native routes and installation origin
	 * @param ActorRoot $roots the effective actor's Files tree
	 * @param FilesAccessGuard $files current scope and visibility of Files result identities
	 * @param ReadableCalendarEvent $events current classified Calendar read
	 * @param ReadableDeckCard $cards current scoped Deck read
	 * @param NoteResource $notes scoped native Notes read
	 */
	public function __construct(
		private IURLGenerator $urls,
		private ActorRoot $roots,
		private FilesAccessGuard $files,
		private ReadableCalendarEvent $events,
		private ReadableDeckCard $cards,
		private NoteResource $notes,
	) {}

	/**
	 * @param string $tool the tool that performed the confirmed write
	 * @param array<string, mixed> $receipt existing server-produced text receipt
	 * @param string $actor authenticated actor
	 * @param ToolAccess $access admission for the additional read
	 * @return string|null same-origin destination, if a native read confirms the identity
	 */
	public function url(string $tool, array $receipt, string $actor, ToolAccess $access): ?string {
		$module = self::MODULES[$tool] ?? null;
		if ($module === null || ($receipt['verified'] ?? true) === false || ($receipt['confirmed'] ?? true) !== true
			|| ($receipt['success'] ?? true) === false || ($receipt['deleted'] ?? false) === true
			|| ($receipt['outcome'] ?? '') === 'uncertain') {
			return null;
		}
		$definition = ['module' => $module, 'operation' => 'read'] + ($module === 'files' ? [] : ['app' => $module]);
		if (!$access->allowed($definition, $actor)) {
			return null;
		}
		$url = match ($module) {
			'files' => $this->file($actor, $receipt),
			'calendar' => $this->event($actor, $receipt),
			'deck' => $this->card($actor, $receipt),
			'notes' => $this->note($actor, $receipt),
		};
		return $this->sameOrigin($url);
	}

	/**
	 * @param ActivityTarget $target Validated historical identity.
	 * @param string $actor Authenticated reader whose module access has been checked.
	 * @return string|null Current link, known only after authorization against native state.
	 */
	public function fromActivity(ActivityTarget $target, string $actor): ?string {
		return match ($target->kind) {
			'file' => $this->readableFileRoute($actor, (int)$target->id),
			'event' => $this->event($actor, ['uid' => $target->id, 'calendar' => $target->calendar]),
			'card' => $this->card($actor, ['id' => $target->id]),
			'note' => $this->note($actor, ['id' => $target->id]),
			default => null,
		};
	}

	/** @param string|null $url A native route. @return string|null Installation-local HTTP(S) route. */
	public function sameOrigin(?string $url): ?string {
		if ($url === null) return null;
		$origin = self::origin($url);
		$base = $this->urls->getAbsoluteURL('/');
		$webroot = rtrim((string)parse_url($base, PHP_URL_PATH), '/');
		$path = rtrim((string)parse_url($url, PHP_URL_PATH), '/');
		return $origin !== null && $origin === self::origin($base) && str_starts_with($path, $webroot . '/') ? $url : null;
	}

	/**
	 * @param string $actor authenticated reader
	 * @param array<string, mixed> $receipt single-file read-back
	 * @return string|null native Files route for a current, unambiguous file
	 */
	private function file(string $actor, array $receipt): ?string {
		$path = $receipt['to'] ?? $receipt['path'] ?? null;
		$id = $receipt['idAfter'] ?? $receipt['toId'] ?? $receipt['fileId'] ?? null;
		$etag = $receipt['etag'] ?? null;
		if (!is_string($path) || (!self::isId($id) && (!is_string($etag) || $etag === ''))) {
			return null;
		}
		$this->files->clearCache();
		$root = $this->roots->get($actor);
		$file = NodeAccess::get($root, $path, $this->files);
		if (!$file instanceof File || ($id !== null && $file->getId() !== $id)) {
			return null;
		}
		if (is_string($etag)) {
			NodeAccess::checkEtag($file, $etag);
		}
		return $this->readableFileRoute($actor, $file->getId());
	}

	/** @param string $actor Authenticated reader. @param int $id Native file ID. @return string|null A readable file in every current mount. */
	private function readableFileRoute(string $actor, int $id): ?string {
		$this->files->clearCache();
		$aliases = $this->roots->get($actor)->getById($id);
		if (!self::isId($id) || $aliases === [] || count($aliases) > 50) {
			return null;
		}
		foreach ($aliases as $alias) {
			if (!$alias instanceof File || !$alias->isReadable() || !$this->files->isVisible($alias)) {
				return null;
			}
		}
		return $this->urls->linkToRouteAbsolute('files.viewcontroller.showFile', ['fileid' => $id]);
	}

	/**
	 * @param string $actor authenticated reader
	 * @param array<string, mixed> $receipt single-event read-back
	 * @return string|null Calendar's direct edit view over the exact DAV object
	 */
	private function event(string $actor, array $receipt): ?string {
		$path = $receipt['to'] ?? $receipt['calendar'] ?? null;
		$uid = $receipt['uid'] ?? null;
		if (!is_string($path) || !is_string($uid) || $uid === '') {
			return null;
		}
		$event = $this->events->read($actor, $path, $uid)->item;
		if ($event === null || ($event['uri'] ?? '') === '') {
			return null;
		}
		$dav = $this->urls->getWebroot() . $event['path'] . rawurlencode($event['uri']);
		return $this->urls->linkToRouteAbsolute('calendar.view.indexdirect.edit', ['objectId' => base64_encode($dav)]);
	}

	/**
	 * @param string $actor authenticated reader
	 * @param array<string, mixed> $receipt single-card read-back
	 * @return string|null current Deck card route
	 */
	private function card(string $actor, array $receipt): ?string {
		$id = $receipt['id'] ?? null;
		$board = $receipt['boardId'] ?? null;
		if (!self::isId($id) || ($board !== null && !self::isId($board))) {
			return null;
		}
		$card = $this->cards->read($actor, $id, $board)->item;
		if (!self::isId($card['boardId'] ?? null)) {
			return null;
		}
		return $this->urls->linkToRouteAbsolute('deck.page.indexCard', ['boardId' => $card['boardId'], 'cardId' => $id]);
	}

	/**
	 * @param string $actor authenticated reader
	 * @param array<string, mixed> $receipt single-note read-back
	 * @return string|null Notes route if the note is still in the readable Notes scope
	 */
	private function note(string $actor, array $receipt): ?string {
		$id = $receipt['id'] ?? null;
		if (!self::isId($id)) {
			return null;
		}
		$this->notes->assertReadable($actor, $id);
		return $this->urls->linkToRouteAbsolute('notes.page.indexnote', ['id' => $id]);
	}

	/** @param mixed $id native item or board identity @return bool whether a positive integer was returned */
	private static function isId(mixed $id): bool {
		return is_int($id) && $id > 0;
	}

	/** @param string $url candidate absolute URL @return array{string,string,int}|null comparable HTTP origin */
	private static function origin(string $url): ?array {
		$parts = parse_url($url);
		if (!is_array($parts) || !isset($parts['host'], $parts['scheme']) || isset($parts['user']) || isset($parts['pass'])
			|| str_contains($url, '\\') || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
			|| filter_var($url, FILTER_VALIDATE_URL) === false) {
			return null;
		}
		$scheme = strtolower($parts['scheme']);
		return [$scheme, strtolower($parts['host']), $parts['port'] ?? ($scheme === 'https' ? 443 : 80)];
	}
}
