<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope;

use InvalidArgumentException;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\Identity\ScopeFamilies;
use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCA\Mcp\Platform\FileAccess\TargetUserFilesContext;
use OCP\Files\IRootFolder;
use OCP\IUserManager;
use OCP\IUserSession;
use Throwable;

/**
 * The native resources of a target user that a resource scope may name (contracts B.4, B.6, F4), through the
 * enumeration source of each scope family (SC-0): Files folders from the user's own tree, calendars and task lists
 * from native CalendarAccess, and Deck boards and own Mail accounts through their modules' ports (SC-DK/SC-MA).
 * It ignores the user's MCP grants and any saved scope: the admin page lists what the account can reach in Nextcloud,
 * never what the MCP view shows.
 *
 * Only the admin scope routes, the personal read of one's own scope and the scope writer's external validation use
 * it; no tool does. It returns names and paths for display, never content.
 */
class NativeResourceEnumerator {
	/** Candidates per page. */
	public const PAGE_SIZE = 50;
	/** Highest page accepted, to bound offsets. */
	public const MAX_PAGE = 10000;
	/** Longest search term accepted. */
	public const MAX_SEARCH = 100;

	private ScopeResourceSources $sources;

	/**
	 * @param IRootFolder $rootFolder Native user trees.
	 * @param NativeCalendars $calendars Native calendar enumeration independent of MCP scope.
	 * @param VisibilityGuard $guard Exclusion tags used to annotate Files candidates.
	 * @param DeckScopeResources $deck Deck boards of a target user, bound by the Deck module (SC-DK).
	 * @param MailScopeResources $mail Own Mail accounts, through the native port bound by MailRegistration (SC-MA).
	 * @param NativeNotes $notes Native Notes folders, independent of MCP policy.
	 * @param NativeTables $tables Native tables and view-only parents, independent of the MCP selection (SC-TB).
	 * @param NativeTalkConversations $talk Native participating conversations, independent of MCP policy (SC-TK).
	 * @param IUserSession $session Request-local active account for target Files mount ACLs.
	 * @param IUserManager $users Live target identities for Files metadata reads.
	 */
	public function __construct(IRootFolder $rootFolder, NativeCalendars $calendars, VisibilityGuard $guard, DeckScopeResources $deck, MailScopeResources $mail, NativeTables $tables, NativeNotes $notes, NativeTalkConversations $talk, IUserSession $session, IUserManager $users) {
		$calendarSource = new CalendarScopeResources($calendars);
		$this->sources = new ScopeResourceSources([
			'files' => new FilesScopeResources(new TargetUserFilesContext($rootFolder, $session, $users), $guard),
			'calendar' => $calendarSource,
			'tasks' => $calendarSource,
			'deck' => $deck,
			'mail' => $mail,
			'tables' => $tables,
			'notes' => $notes,
			'talk' => $talk,
		]);
	}

	/**
	 * The ids of the list the target user cannot reach natively: a Files id must be a readable folder of the user's
	 * tree, a calendar id one of the user's visible calendars of the module's component. A failure to read the
	 * user's resources is unavailability, not an answer about them: the save is refused with a retryable 503.
	 *
	 * @param string $uid target user
	 * @param string $module one of ScopeFamilies::modules()
	 * @param list<string> $ids canonical ids of the module's family
	 * @return list<string> the unreachable ids, in the given order; empty when all are reachable
	 * @throws InvalidArgumentException for an unknown module
	 * @throws PolicyUnavailable when the user's resources cannot be read
	 */
	public function inaccessible(string $uid, string $module, array $ids): array {
		$source = $this->sources->for($module);
		if ($ids === []) {
			return [];
		}
		try {
			return $source->inaccessible($uid, $module, $ids);
		} catch (Throwable $e) {
			throw new PolicyUnavailable('Native resources unavailable', previous: $e);
		}
	}

	/**
	 * One page of candidates: the subfolders of $parent (the user's root when null), or the user's calendars or task
	 * lists, whose name contains $search ignoring case, ordered by name. Pages never truncate: total counts every
	 * match and hasMore says whether another page follows.
	 *
	 * @param string $uid target user
	 * @param string $module one of ScopeFamilies::modules()
	 * @param string $search term matched against the name; '' for every candidate
	 * @param int $page 1-based page
	 * @param string|null $parent Files only: id of the folder whose subfolders are listed
	 * @return array{items:list<array{id:string, name:string, path:?string, excluded:bool}>, page:int, pageSize:int, total:int, hasMore:bool, parent:?array{id:string, name:string, path:?string, excluded:bool}}
	 * @throws InvalidArgumentException for an unknown module, a page out of range, an oversized term, or a parent
	 *         that is not a readable folder of the user, or one given for a calendar module
	 * @throws PolicyUnavailable when the user's resources cannot be read
	 */
	public function candidates(string $uid, string $module, string $search, int $page, ?string $parent = null): array {
		$source = $this->sources->for($module);
		$identity = ScopeFamilies::for($module);
		$search = trim($search);
		if ($page < 1 || $page > self::MAX_PAGE || mb_strlen($search) > self::MAX_SEARCH
			|| ($parent !== null && !$identity->accepts($parent))) {
			throw new InvalidArgumentException('Invalid request');
		}
		try {
			$listing = $source->candidates($uid, $module, $parent);
		} catch (InvalidArgumentException $e) {
			throw $e;
		} catch (Throwable $e) {
			throw new PolicyUnavailable('Native resources unavailable', previous: $e);
		}
		$items = $listing['items'];
		if ($search !== '') {
			$needle = mb_strtolower($search);
			$items = array_values(array_filter($items, static fn (array $item): bool => str_contains(mb_strtolower($item['name']), $needle)));
		}
		// A stable order across pages: name ignoring case, then the exact name, then the id.
		usort($items, static fn (array $a, array $b): int => [mb_strtolower($a['name']), $a['name']] <=> [mb_strtolower($b['name']), $b['name']]
			?: $identity->compare($a['id'], $b['id']));
		$offset = ($page - 1) * self::PAGE_SIZE;
		return [
			'items' => array_slice($items, $offset, self::PAGE_SIZE),
			'page' => $page,
			'pageSize' => self::PAGE_SIZE,
			'total' => count($items),
			'hasMore' => count($items) > $offset + self::PAGE_SIZE,
			'parent' => $listing['parent'],
		];
	}

	/**
	 * Names the saved resources of a scope for display. A resource the user no longer reaches (deleted, unshared)
	 * is reported as not found, without a name.
	 *
	 * @param string $uid target user
	 * @param string $module one of ScopeFamilies::modules()
	 * @param list<string> $ids canonical ids of the saved scope
	 * @return list<array{id:string, found:bool, name:?string, path:?string, excluded:bool}> in the given order
	 * @throws InvalidArgumentException for an unknown module
	 * @throws PolicyUnavailable when the user's resources cannot be read
	 */
	public function describe(string $uid, string $module, array $ids): array {
		$source = $this->sources->for($module);
		if ($ids === []) {
			return [];
		}
		try {
			$named = $source->named($uid, $module, $ids);
		} catch (Throwable $e) {
			throw new PolicyUnavailable('Native resources unavailable', previous: $e);
		}
		return array_map(static fn (string $id): array => isset($named[$id])
			? ['id' => $named[$id]['id'], 'found' => true] + $named[$id]
			: ['id' => $id, 'found' => false, 'name' => null, 'path' => null, 'excluded' => false], $ids);
	}
}
