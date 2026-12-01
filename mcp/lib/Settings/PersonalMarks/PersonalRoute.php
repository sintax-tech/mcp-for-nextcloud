<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Settings\PersonalMarks;

use Closure;
use InvalidArgumentException;
use OCA\Mcp\Access\Policy\PolicyConflict;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\Policy\ScopeInactive;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IUserSession;

/**
 * Runs one personal UI-SC route for the enabled session owner and maps every refusal the same way for all of them:
 * no enabled session 401, another uid 403, a malformed request 400 (before any port), a foreign or missing item, mark,
 * receipt or reference 404, a stale revision 409 and an unreadable policy or a closed activation barrier the same generic 503, never an empty or permissive answer.
 */
final class PersonalRoute {
	/**
	 * @param IUserSession $userSession the signed-in user
	 * @param ItemProtectionAvailability $availability Joint code activation gate, evaluated only after native session admission.
	 * @return void No value is returned.
	 */
	public function __construct(private IUserSession $userSession, private ItemProtectionAvailability $availability = new ItemProtectionAvailability()) {}

	/**
	 * @param string $uid requested uid, '' for the session's own
	 * @param Closure(string): (array|Closure(): array) $work given the session owner, reads the request (an
	 *        InvalidArgumentException here is 400) and either answers or returns the port call, whose own
	 *        InvalidArgumentException means "not found" (404)
	 * @return JSONResponse the answer or the mapped refusal
	 */
	public function run(string $uid, Closure $work): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null || !$user->isEnabled()) {
			return new JSONResponse(['error' => 'Unauthorized'], Http::STATUS_UNAUTHORIZED);
		}
		$actor = $user->getUID();
		if ($uid !== '' && $uid !== $actor) {
			return new JSONResponse(['error' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}
		try {
			$this->availability->assertOpen();
			$prepared = $work($actor);
		} catch (InvalidArgumentException) {
			return new JSONResponse(['error' => 'Invalid'], Http::STATUS_BAD_REQUEST);
		} catch (PolicyUnavailable|ScopeInactive) {
			return new JSONResponse(['error' => 'Unavailable'], Http::STATUS_SERVICE_UNAVAILABLE);
		}
		if (!$prepared instanceof Closure) {
			return new JSONResponse($prepared);
		}
		try {
			return new JSONResponse($prepared());
		} catch (InvalidArgumentException) {
			return new JSONResponse(['error' => 'NotFound'], Http::STATUS_NOT_FOUND);
		} catch (PolicyConflict) {
			return new JSONResponse(['error' => 'Conflict'], Http::STATUS_CONFLICT);
		} catch (PolicyUnavailable|ScopeInactive) {
			return new JSONResponse(['error' => 'Unavailable'], Http::STATUS_SERVICE_UNAVAILABLE);
		}
	}
}
