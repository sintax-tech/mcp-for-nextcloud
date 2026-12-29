<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Integration;

use OCA\Forms\Constants;
use OCP\Share\IShare;

/** Projects existing public share IDs to native editors without reading the credential field. */
final class PublicLinkShaper {
	/**
	 * @param array<array<string,mixed>> $shares Native getShares result, never serialized wholesale.
	 * @return list<array{shareId:int,embedEnabled:bool}> Existing public share metadata.
	 */
	public function of(array $shares): array {
		$result = [];
		foreach ($shares as $share) {
			if (($share['shareType'] ?? null) === IShare::TYPE_LINK) {
				$result[] = ['shareId' => (int)$share['id'], 'embedEnabled' => in_array(Constants::PERMISSION_EMBED, $share['permissions'], true)];
			}
		}
		return $result;
	}
}
