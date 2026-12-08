<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Guests;

use OCA\Mcp\Platform\Compat\AppEnablement;
use OCP\App\IAppManager;
use Throwable;

/**
 * Whether Guests hides external storage from a user, read from the same native answers as
 * {@see GuestRestrictions::hidesExternalStorage()}, with a failed read kept apart from a known answer.
 *
 * The tools keep the fail-closed reading of GuestRestrictions, where a failure hides external storage. An answer that
 * reports what the connector would do with a node (the protection property of Files) cannot turn that failure into
 * "reachable" for a node on internal storage, so it asks here and reports the failure as unknown.
 */
final class ExternalStorageReading {
	/** @var array<string, bool|null> answers of {@see self::hides()} in this request, by user */
	private array $answers = [];

	/**
	 * @param IAppManager $appManager checks whether Guests is enabled before any native call
	 * @param NativeGuests $nativeGuests lazy native Guests answers, supplied by the owning module
	 */
	public function __construct(
		private IAppManager $appManager,
		private NativeGuests $nativeGuests,
	) {
	}

	/**
	 * @param string $userId user whose files are reached
	 * @return bool|null true when Guests hides external storage from the user, false when it does not, null when the
	 *                   answer cannot be read
	 */
	public function hides(string $userId): ?bool {
		if (array_key_exists($userId, $this->answers)) {
			return $this->answers[$userId];
		}
		try {
			$hides = AppEnablement::forAnyone($this->appManager, GuestRestrictions::APP)
				&& $this->nativeGuests->isGuest($userId)
				&& !$this->nativeGuests->allowExternalStorage();
		} catch (Throwable) {
			$hides = null;
		}
		return $this->answers[$userId] = $hides;
	}
}
