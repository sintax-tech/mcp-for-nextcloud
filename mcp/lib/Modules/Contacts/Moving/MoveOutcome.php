<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Moving;

/** Where a confirmed move ended. Each case states only what was read back from both address books. */
enum MoveOutcome: string {
	/** The verified copy is in the destination and the source no longer has the contact. */
	case Moved = 'moved';

	/** The destination stored something else, so the original was not removed: both address books have the contact. */
	case CopyDiffers = 'copy_differs';

	/** The verified copy is in the destination and the source still has the contact. */
	case SourceNotRemoved = 'source_not_removed';

	/** A write may have taken effect, but the server failed or one of the address books could not be read back. */
	case Uncertain = 'uncertain';

	/** @return bool|null whether both address books have the contact, or null when that was not confirmed */
	public function inBoth(): ?bool {
		return match ($this) {
			self::Moved => false,
			self::CopyDiffers, self::SourceNotRemoved => true,
			self::Uncertain => null,
		};
	}
}
