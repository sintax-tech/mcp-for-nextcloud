<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\News;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;

/** Safe user-facing failures for News read operations; hides native exceptions and existence details. */
final class NewsRefusal extends ToolFailure {
	/** @return self When the requested article does not exist or belongs to another user or deleted feed. */
	public static function missingItem(): self {
		return new self(Translator::t('News article not found.'));
	}

	/** @return self When the requested feed does not exist for the caller. */
	public static function missingFeed(): self {
		return new self(Translator::t('News feed not found.'));
	}

	/** @return self When the requested folder does not exist for the caller. */
	public static function missingFolder(): self {
		return new self(Translator::t('News folder not found.'));
	}

	/** @return self When an article page cursor does not match the current query or cannot be decoded. */
	public static function invalidCursor(): self {
		return new self(Translator::t('Invalid News cursor. Use nextCursor with the same filters, or omit it to restart.'));
	}

	/** @return self When the News app or its native services fail unexpectedly. */
	public static function unavailable(): self {
		return new self(Translator::t('News is currently unavailable.'));
	}
}
