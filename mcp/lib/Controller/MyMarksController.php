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
use OCA\Mcp\Access\Excluding\Personal\PersonalOccurrenceCandidates;
use OCA\Mcp\Access\Policy\PolicyConflict;
use OCA\Mcp\Settings\PersonalMarks\MarkRequest;
use OCA\Mcp\Settings\PersonalMarks\ItemProtectionAvailability;
use OCA\Mcp\Settings\PersonalMarks\OwnMarksList;
use OCA\Mcp\Settings\PersonalMarks\PersonalPicker;
use OCA\Mcp\Settings\PersonalMarks\PersonalRoute;
use OCP\AppFramework\Controller;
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
	private PersonalRoute $route;

	/**
	 * @param string $appName app id
	 * @param IRequest $request current request
	 * @param PersonalMarks $marks the owner's marks (EX-2 facade)
	 * @param PersonalCardCandidates $cards native Deck reading for the owner
	 * @param PersonalEventCandidates $events native Calendar reading for the owner
	 * @param PersonalOccurrenceCandidates $occurrences native occurrences of one series for the owner (EX-2c)
	 * @param IUserSession $userSession the signed-in user
	 * @param ItemProtectionAvailability $availability Joint code activation gate, evaluated only after native session admission.
	 * @return void No value is returned.
	 */
	public function __construct(string $appName, IRequest $request, private PersonalMarks $marks, private PersonalCardCandidates $cards,
		private PersonalEventCandidates $events, private PersonalOccurrenceCandidates $occurrences, private IUserSession $userSession, ItemProtectionAvailability $availability = new ItemProtectionAvailability()) {
		parent::__construct($appName, $request);
		$this->read = new MarkRequest($request);
		$this->route = new PersonalRoute($userSession, $availability);
	}

	/**
	 * @param int $page 1-based page of the owner's marks
	 * @param string $uid optional; when given it must be the session user's own uid
	 * @return JSONResponse the owner's marks with titles read again for the owner only
	 */
	#[NoAdminRequired]
	public function index(int $page = 1, string $uid = ''): JSONResponse {
		return $this->route->run($uid, function (string $actor) use ($page): array {
			if ($page < 1 || $page > 10000) {
				throw new InvalidArgumentException('Invalid request');
			}
			return (new OwnMarksList($this->marks, $this->cards, $this->events, $this->occurrences))->page($actor, $page);
		});
	}

	/**
	 * @param string $kind card, event or occurrence
	 * @return JSONResponse boards/calendars, or native candidates with boolean status
	 */
	#[NoAdminRequired]
	public function candidates(string $kind): JSONResponse {
		$picker = new PersonalPicker($this->cards, $this->events, $this->occurrences, $this->marks, $this->read);
		return $this->route->run('', fn (string $actor): array => $picker->page($actor, $kind));
	}

	/** @return JSONResponse {revision, receiptId, changed} of marking one item for the owner's MCP clients */
	#[NoAdminRequired]
	public function create(): JSONResponse {
		return $this->route->run('', function (string $actor): Closure {
			[$revision, $target] = [$this->read->revision(), $this->read->target($actor)];
			return fn (): array => $this->marks->mark($actor, $revision, $target);
		});
	}

	/**
	 * @param string $ref opaque mark id from the list
	 * @return JSONResponse {revision, receiptId, changed} of removing the owner's own mark
	 */
	#[NoAdminRequired]
	public function destroy(string $ref): JSONResponse {
		return $this->route->run('', function (string $actor) use ($ref): Closure {
			$revision = $this->read->revision();
			return fn (): array => $this->marks->unmark($actor, $revision, $ref);
		});
	}

	/** @return JSONResponse {revision, receiptId, changed} of undoing the owner's own last change; any unusable receipt is one generic 404 */
	#[NoAdminRequired]
	public function undo(): JSONResponse {
		return $this->route->run('', function (string $actor): Closure {
			$receipt = $this->read->opaque('receiptId');
			return function () use ($actor, $receipt): array {
				try {
					return $this->marks->undo($actor, $receipt);
				} catch (PolicyConflict) {
					// A receipt whose revision moved is refused like a foreign, expired or reused one.
					throw new InvalidArgumentException('Not found');
				}
			};
		});
	}

}
