<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Searching;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Images\ImageSearchMessages;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;

/**
 * The one user-visible system tag whose name is exactly the requested one.
 *
 * The native catalog is read with its visibility filter (getAllTags(true, name)), which narrows by a case-insensitive
 * substring; the name is then compared exactly. An invisible tag never matches, for administrators too, and neither
 * does an MCP exclusion tag. No match and several matches get the same refusal, so the answer tells nothing about
 * invisible or duplicate tags. An exclusion selection that cannot be read fails the call.
 */
final class VisibleTagLookup {
	/**
	 * @param ISystemTagManager $tags native tag catalog
	 * @param FilesAccessGuard $guard source of the MCP exclusion tag IDs and of their readability
	 */
	public function __construct(
		private ISystemTagManager $tags,
		private FilesAccessGuard $guard,
	) {
	}

	/**
	 * @param string $name exact tag name the caller gave
	 * @return ISystemTag the only user-visible, non-exclusion tag with that name
	 * @throws ToolFailure the tag-not-found refusal for no match or several matches
	 * @throws PolicyUnavailable when the MCP exclusion selection cannot be read
	 */
	public function find(string $name): ISystemTag {
		$hidden = $this->guard->getHiddenTagIds();
		if (!$this->guard->isConfigurationValid()) {
			throw new PolicyUnavailable('Cannot read the exclusion tags');
		}
		$matches = array_values(array_filter($this->tags->getAllTags(true, $name), static fn (ISystemTag $tag): bool => $tag->isUserVisible()
			&& $tag->getName() === $name && !in_array((string)$tag->getId(), $hidden, true)));
		if (count($matches) !== 1) {
			throw new ToolFailure(ImageSearchMessages::tagNotFound());
		}
		return $matches[0];
	}
}
