<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use Closure;
use OCA\Deck\Db\Card;
use OCA\Deck\Db\CardMapper;
use OCA\Deck\Service\CardService;
use OCA\Deck\Service\CommentService;
use OCA\Mcp\Mcp\Tools\CapabilityProbe;
use OCA\Mcp\Platform\Compat\AppEnablement;
use OCP\App\IAppManager;
use OCP\Comments\ICommentsManager;
use OCP\Util;

/** Fail-closed, lazy native API detection; no Deck service is instantiated for catalogue discovery. */
final class DeckCapabilities implements CapabilityProbe, \OCA\Mcp\Access\Grants\DeckMembershipAvailability {
	/** Exact releases proved in containers; newer patches still require the matching line and native shape. */
	public const PROVEN = [34 => '1.18.5', 35 => '1.19.0'];
	/** Exclusive upper bound per server major. Review the comment plan warning before changing these bounds. */
	private const EXCLUSIVE_MAXIMUM = [34 => '1.19.0', 35 => '1.20.0'];

	private ?Closure $nativeProbe;

	/**
	 * @param IAppManager $apps Installed/enabled Deck version.
	 * @param int|null $nextcloudMajor Server major, null to read the real public version API.
	 * @param callable(string, string): bool|null $nativeProbe Test seam; default checks native methods/properties.
	 */
	public function __construct(private IAppManager $apps, private ?int $nextcloudMajor = null,
		?callable $nativeProbe = null) {
		$this->nativeProbe = $nativeProbe === null ? null : Closure::fromCallable($nativeProbe);
	}

	/** {@inheritDoc} */
	public function keys(): array {
		return ['deck.dependencies', 'deck.comments', 'deck.comment-edit', 'deck.comment-delete', 'deck.members', 'deck.member-writes', ...array_keys(DeckTrashApi::TOOLS), ...array_keys(BoardEditApi::TOOLS), BoardCloneApi::KEY, LabelAlignmentApi::COMPARE, LabelAlignmentApi::ALIGN];
	}

	/**
	 * {@inheritDoc}
	 *
	 * An unknown key is false. The registry handles exceptions and closes discovery.
	 */
	public function supports(string $key): bool {
		return match ($key) {
			BoardCloneApi::KEY => $this->supportsVersion()
				&& BoardCloneApi::supports($this->nativeProbe ?? method_exists(...))
				&& ($this->nativeProbe !== null || BoardCloneApi::signature()),
			LabelAlignmentApi::COMPARE, LabelAlignmentApi::ALIGN => $this->supportsVersion()
				&& LabelAlignmentApi::supports($key === LabelAlignmentApi::ALIGN, $this->nativeProbe ?? method_exists(...)),
			'deck.dependencies' => $this->dependencies(),
			'deck.comments' => $this->comments(),
			'deck.comment-edit' => $this->commentChange('update'),
			'deck.comment-delete' => $this->commentChange('delete'),
			'deck.members', 'deck.member-writes' => $this->supportsVersion() && DeckMemberApi::supports($key, $this->nativeProbe ?? method_exists(...)),
			'deck.archive-read', 'deck.trash-read', 'deck.trash-restore' => $this->supportsVersion()
				&& DeckTrashApi::supports($key, $this->nativeProbe ?? method_exists(...))
				&& ($key !== 'deck.trash-restore' || $this->nativeProbe !== null || DeckTrashApi::restoreSignature()),
			'deck.board-update', 'deck.stack-update', 'deck.stack-reorder' => $this->supportsVersion()
				&& BoardEditApi::supports($key, $this->nativeProbe ?? method_exists(...)),
			default => false,
		};
	}

	/** @return bool Whether the supported Deck line and server expose each required comment operation. */
	private function comments(): bool {
		if (!$this->supportsVersion()) {
			return false;
		}
		$probe = $this->nativeProbe ?? method_exists(...);
		return $probe(CommentService::class, 'create') && $probe(CommentService::class, 'getFormatted')
			&& $probe(ICommentsManager::class, 'getCommentsWithVerbForObjectSinceComment');
	}

	/** @param string $method Native change method.
	 * @return bool Whether this version exposes the requested change and read-back APIs. */
	private function commentChange(string $method): bool {
		$probe = $this->nativeProbe ?? method_exists(...);
		return $this->comments() && $probe(CommentService::class, $method) && $probe(ICommentsManager::class, 'get');
	}

	/** {@inheritDoc} */
	public function capabilityReason(): ?array {
		$read = $write = false;
		$trash = $editing = [];
		$clone = [BoardCloneApi::TOOL];
		$align = ['deck_compare_labels', 'deck_align_labels'];
		try {
			if (!AppEnablement::forAnyone($this->apps, 'deck')) {
				return null;
			}
			$clone = $this->supports(BoardCloneApi::KEY) ? [] : $clone;
			foreach ([LabelAlignmentApi::COMPARE => 'deck_compare_labels', LabelAlignmentApi::ALIGN => 'deck_align_labels'] as $key => $tool) {
				if ($this->supports($key)) {
					$align = array_values(array_diff($align, [$tool]));
				}
			}
			$read = $this->supports('deck.members');
			$write = $read && $this->supports('deck.member-writes');
			foreach (DeckTrashApi::TOOLS as $key => $tool) {
				if (!$this->supports($key)) {
					$trash[] = $tool;
				}
			}
			foreach (BoardEditApi::TOOLS as $key => $tools) {
				if (!$this->supports($key)) {
					array_push($editing, ...$tools);
				}
			}
		} catch (\Throwable) {
			$trash = array_values(DeckTrashApi::TOOLS);
			$editing = array_merge(...array_values(BoardEditApi::TOOLS));
		}
		$members = $write ? [] : [...($read ? [] : ['deck_list_members']),
			'deck_add_member', 'deck_set_member_permissions', 'deck_remove_member'];
		$codes = array_keys(array_filter(['deck_members_api' => $members, 'deck_trash_api' => $trash, 'deck_board_edit_api' => $editing, 'deck_board_clone_api' => $clone, 'deck_label_alignment_api' => $align]));
		if ($codes === []) {
			return null;
		}
		return ['code' => count($codes) === 1 ? $codes[0] : 'deck_tools_api',
			'operations' => [...($members === [] ? [] : ['share']), ...(count($editing) === 4 ? ['boards'] : [])],
			'tools' => [...$members, ...$trash, ...$editing, ...$clone, ...$align]];
	}

	/** @return bool Whether this compatible installation exposes the native dependency API. */
	public function dependencies(): bool {
		if (!$this->supportsVersion()) {
			return false;
		}
		$probe = $this->nativeProbe ?? static fn (string $class, string $member): bool =>
			$member === 'dependentCards' ? property_exists($class, $member) : method_exists($class, $member);
		foreach ([[CardService::class, 'assignDependentCard'], [CardService::class, 'removeDependentCard'],
			[CardMapper::class, 'findDependenciesForCards'], [Card::class, 'dependentCards']] as [$class, $member]) {
			if (!$probe($class, $member)) {
				return false;
			}
		}
		return true;
	}

	/** @return bool Whether Deck is enabled and within the proven release line for this server. */
	private function supportsVersion(): bool {
		$version = (string)$this->apps->getAppVersion('deck');
		if ($version === '') {
			return false;
		}
		$major = $this->nextcloudMajor ?? (int)Util::getVersion()[0];
		$minimum = self::PROVEN[$major] ?? null;
		$maximum = self::EXCLUSIVE_MAXIMUM[$major] ?? null;
		return $minimum !== null && $maximum !== null && version_compare($version, $minimum, '>=')
			&& version_compare($version, $maximum, '<') && AppEnablement::forAnyone($this->apps, 'deck');
	}
}
