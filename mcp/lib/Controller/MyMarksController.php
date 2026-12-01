<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Controller;

use Closure;
use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Personal\PersonalCardCandidates;
use OCA\Mcp\Access\Excluding\Personal\PersonalEventCandidates;
use OCA\Mcp\Access\Excluding\Personal\PersonalMarks;
use OCA\Mcp\Access\Policy\PolicyConflict;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Settings\PersonalMarks\MarkRequest;
use OCA\Mcp\Settings\PersonalMarks\OwnMarksList;
use OCA\Mcp\Settings\PersonalMarks\PersonalPicker;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The signed-in user's own personal marks (UI-SC, beside MyScopeController): list, pick, mark, unmark and undo. Every
 * call is the session owner's own; a uid naming anyone else is refused before any port is asked. CSRF stays on. Bounds
 * are checked before Deck or Calendar (400); a foreign mark, an administrative rule and a foreign or used receipt answer
 * like a missing one (404); a stale revision is a conflict (409); an unreadable policy is unavailability (503).
 */
class MyMarksController extends Controller {
	private MarkRequest $read;

	/**
	 * @param string $appName app id
	 * @param IRequest $request current request
	 * @param PersonalMarks $marks the owner's marks (EX-2 facade)
	 * @param PersonalCardCandidates $cards native Deck reading for the owner
	 * @param PersonalEventCandidates $events native Calendar reading for the owner
	 * @param IUserSession $userSession the signed-in user
	 */
	public function __construct(string $appName, IRequest $request, private PersonalMarks $marks, private PersonalCardCandidates $cards,
		private PersonalEventCandidates $events, private IUserSession $userSession) {
		parent::__construct($appName, $request);
		$this->read = new MarkRequest($request);
	}

	/**
	 * @param int $page 1-based page of the owner's marks
	 * @param string $uid optional; when given it must be the session user's own uid
	 * @return JSONResponse the owner's marks with titles read again for the owner only
	 */
	#[NoAdminRequired]
	public function index(int $page = 1, string $uid = ''): JSONResponse {
		return $this->own($uid, function (string $actor) use ($page): array {
			if ($page < 1 || $page > 10000) {
				throw new InvalidArgumentException('Invalid request');
			}
			return (new OwnMarksList($this->marks, $this->cards, $this->events))->page($actor, $page);
		}, false);
	}

	/**
	 * @param string $kind card or event
	 * @return JSONResponse boards/calendars, or native candidates with boolean status
	 */
	#[NoAdminRequired]
	public function candidates(string $kind): JSONResponse {
		return $this->own('', fn (string $actor): array => (new PersonalPicker($this->cards, $this->events, $this->marks, $this->read))->page($actor, $kind), false);
	}

	/** @return JSONResponse {revision, receiptId, changed} of marking one item for the owner's MCP clients */
	#[NoAdminRequired]
	public function create(): JSONResponse {
		return $this->own('', function (string $actor): Closure {
			[$revision, $target] = [$this->read->revision(), $this->read->target($actor)];
			return fn (): array => $this->marks->mark($actor, $revision, $target);
		}, true);
	}

	/**
	 * @param string $ref opaque mark id from the list
	 * @return JSONResponse {revision, receiptId, changed} of removing the owner's own mark
	 */
	#[NoAdminRequired]
	public function destroy(string $ref): JSONResponse {
		return $this->own('', function (string $actor) use ($ref): Closure {
			$revision = $this->read->revision();
			return fn (): array => $this->marks->unmark($actor, $revision, $ref);
		}, true);
	}

	/** @return JSONResponse {revision, receiptId, changed} of undoing the owner's own last change */
	#[NoAdminRequired]
	public function undo(): JSONResponse {
		return $this->own('', function (string $actor): Closure {
			$receipt = $this->read->opaque('receiptId');
			return fn (): array => $this->marks->undo($actor, $receipt);
		}, true);
	}

	/**
	 * Runs one route for the enabled session owner and maps every refusal the same way.
	 *
	 * @param string $uid requested uid, '' for the session's own
	 * @param Closure(string): (array|Closure(): array) $work reads the request (400 when malformed), then answers or
	 *        returns the port call whose own InvalidArgumentException means "not found" (404)
	 * @param bool $twoStep whether $work returns the port call separately from the request reading
	 */
	private function own(string $uid, Closure $work, bool $twoStep): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null || !$user->isEnabled()) {
			return new JSONResponse(['error' => 'Unauthorized'], Http::STATUS_UNAUTHORIZED);
		}
		$actor = $user->getUID();
		if ($uid !== '' && $uid !== $actor) {
			return new JSONResponse(['error' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}
		try {
			$prepared = $work($actor);
		} catch (InvalidArgumentException) {
			return new JSONResponse(['error' => 'Invalid'], Http::STATUS_BAD_REQUEST);
		} catch (PolicyUnavailable) {
			return new JSONResponse(['error' => 'Unavailable'], Http::STATUS_SERVICE_UNAVAILABLE);
		}
		if (!$twoStep) {
			return new JSONResponse($prepared);
		}
		try {
			return new JSONResponse($prepared());
		} catch (InvalidArgumentException) {
			return new JSONResponse(['error' => 'NotFound'], Http::STATUS_NOT_FOUND);
		} catch (PolicyConflict) {
			return new JSONResponse(['error' => 'Conflict'], Http::STATUS_CONFLICT);
		} catch (PolicyUnavailable) {
			return new JSONResponse(['error' => 'Unavailable'], Http::STATUS_SERVICE_UNAVAILABLE);
		}
	}
}
