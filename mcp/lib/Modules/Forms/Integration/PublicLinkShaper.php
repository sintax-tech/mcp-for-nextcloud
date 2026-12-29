<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Integration;

use OCA\Forms\Constants;
use OCP\IURLGenerator;
use OCP\Share\IShare;

/** Projects existing public routes for callers with native editor access. */
final class PublicLinkShaper {
	/** @param IURLGenerator $urls Native public and embedded Forms routes. */
	public function __construct(private IURLGenerator $urls) {}

	/**
	 * @param array<array<string,mixed>> $shares Native getShares result, never serialized wholesale.
	 * @return list<array{shareId:int,url:string,embedUrl?:string,embedEnabled:bool}> Existing native public routes.
	 */
	public function of(array $shares): array {
		$result = [];
		foreach ($shares as $share) {
			if (($share['shareType'] ?? null) !== IShare::TYPE_LINK) {
				continue;
			}
			$hash = ['hash' => $share['shareWith']];
			$link = ['shareId' => (int)$share['id'], 'url' => $this->urls->linkToRouteAbsolute('forms.page.publicLinkView', $hash)];
			$embed = in_array(Constants::PERMISSION_EMBED, $share['permissions'], true);
			if ($embed) {
				$link['embedUrl'] = $this->urls->linkToRouteAbsolute('forms.page.embeddedFormView', $hash);
			}
			$result[] = $link + ['embedEnabled' => $embed];
		}
		return $result;
	}
}
