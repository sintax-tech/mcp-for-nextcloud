<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\News;

use OCA\Mcp\Mcp\Tools\CatalogModule;
use OCA\Mcp\Mcp\Tools\Tool;
use OCA\Mcp\Modules\News\Presentation\NewsGuideNotes;

/** Read-only Nextcloud News module exposing feeds, filtered item listings, and plain-text articles. */
final class NewsModule extends CatalogModule {
	/** @return list<class-string<Tool>> Ordered News tools. */
	public static function catalog(): array {
		return NewsToolCatalog::TOOLS;
	}

	/** @return class-string<NewsRegistration> Module capability registration. */
	public static function registration(): ?string {
		return NewsRegistration::class;
	}

	/** @return list<string> Guide notes describing News availability, ordering, and untrusted data. */
	public function guideNotes(): array {
		return NewsGuideNotes::notes();
	}
}
