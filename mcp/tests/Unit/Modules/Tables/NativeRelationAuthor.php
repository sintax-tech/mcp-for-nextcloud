<?php
/*
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

/**
 * The text Tables stores for the settings of a relation. The four private methods are the ones of ColumnService in the release
 * 2.5.0, the same in 2.4.0, with the names of its Column constants written out and the access check of another target left out.
 */
final class NativeRelationAuthor {
	/** @param string|null $received Settings of the request. @param string $uid Caller. @param string|null $stored Settings of the entity Tables read. @return string|null Settings that Tables compares and stores. */
	public static function authorize(?string $received, string $uid, ?string $stored): ?string {
		$self = new self();
		$target = $self->parseRelationTarget($received);
		if ($target !== null && $target === $self->parseRelationTarget($stored)) {
			return $self->setRelationTargetAuthor($received, $self->getRelationTargetAuthor($stored));
		}
		return $self->setRelationTargetAuthor($received, $uid);
	}

	/** @param array<string,mixed> $settings Settings. @return bool Whether the target is complete. */
	private function hasRelationTarget(array $settings): bool {
		return !empty($settings['relationType'])
			&& !empty($settings['targetId'])
			&& !empty($settings['labelColumn']);
	}

	/** @param string|null $customSettings Settings. @return array{type: string, targetId: int, labelColumn: int}|null Target. */
	private function parseRelationTarget(?string $customSettings): ?array {
		$settings = $customSettings !== null ? json_decode($customSettings, true) : null;
		if (!is_array($settings) || !$this->hasRelationTarget($settings)) {
			return null;
		}

		return [
			'type' => (string)$settings['relationType'],
			'targetId' => (int)$settings['targetId'],
			'labelColumn' => (int)$settings['labelColumn'],
		];
	}

	/** @param string|null $customSettings Settings. @param string|null $userId Author. @return string|null Settings with that author. */
	private function setRelationTargetAuthor(?string $customSettings, ?string $userId): ?string {
		if ($customSettings === null) {
			return null;
		}
		$settings = json_decode($customSettings, true);
		if (!is_array($settings)) {
			return $customSettings;
		}

		unset($settings['targetSetBy']);
		if ((string)$userId !== '' && $this->hasRelationTarget($settings)) {
			$settings['targetSetBy'] = $userId;
		}

		return json_encode($settings, JSON_THROW_ON_ERROR);
	}

	/** @param string|null $customSettings Settings. @return string|null Author. */
	private function getRelationTargetAuthor(?string $customSettings): ?string {
		$settings = $customSettings !== null ? json_decode($customSettings, true) : null;
		return is_array($settings) && isset($settings['targetSetBy']) ? (string)$settings['targetSetBy'] : null;
	}
}
