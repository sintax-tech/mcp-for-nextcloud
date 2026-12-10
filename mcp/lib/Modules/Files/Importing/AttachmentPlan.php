<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Importing;

/** What a plan shows of an attachment: the declared name and type and the origin host; never the URL or the client's id. */
final class AttachmentPlan {
	/** Static helper only. */
	private function __construct() {
	}

	/**
	 * @param AttachmentReference $attachment the admitted attachment
	 * @return array{host: string, fileName: string|null, mimeType: string|null} the plan entry
	 */
	public static function describe(AttachmentReference $attachment): array {
		return ['host' => $attachment->host(), 'fileName' => $attachment->fileName(), 'mimeType' => $attachment->mimeType()];
	}
}
