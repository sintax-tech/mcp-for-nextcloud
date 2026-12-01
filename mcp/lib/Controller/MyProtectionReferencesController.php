<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Controller;

use Closure;
use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Personal\OccurrenceAdmissionReferences;
use OCA\Mcp\Settings\PersonalMarks\MarkRequest;
use OCA\Mcp\Settings\PersonalMarks\ItemProtectionAvailability;
use OCA\Mcp\Settings\PersonalMarks\PersonalRoute;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The signed-in user's occurrence protection references (UI-SC, coordinator decision of 01/12/2026): issue one only on
 * the user's explicit request for an occurrence just selected natively, list and revoke the user's own live ones.
 * Every call is the session owner's own and keeps CSRF on; refusals are mapped once by PersonalRoute. The service
 * reopens the selection natively; nothing here reaches an administrator.
 */
class MyProtectionReferencesController extends Controller {
	private MarkRequest $read;
	private PersonalRoute $route;

	/**
	 * @param string $appName app id
	 * @param IRequest $request current request
	 * @param OccurrenceAdmissionReferences $references the owner's references (EX-2c)
	 * @param IUserSession $userSession the signed-in user
	 * @param ItemProtectionAvailability $availability Joint code activation gate, evaluated only after native session admission.
	 * @return void No value is returned.
	 */
	public function __construct(string $appName, IRequest $request, private OccurrenceAdmissionReferences $references, IUserSession $userSession, ItemProtectionAvailability $availability = new ItemProtectionAvailability()) {
		parent::__construct($appName, $request);
		$this->read = new MarkRequest($request);
		$this->route = new PersonalRoute($userSession, $availability);
	}

	/**
	 * @param int $page 1-based page of the owner's live references
	 * @return JSONResponse {revision, items: list<{reference, uid, rid, createdAt, expiresAt}>, page, pageSize, hasMore}
	 */
	#[NoAdminRequired]
	public function index(int $page = 1): JSONResponse {
		return $this->route->run('', function (string $actor) use ($page): Closure {
			if ($page < 1 || $page > 10000) {
				throw new InvalidArgumentException('Invalid request');
			}
			return fn (): array => $this->references->list($actor, $page);
		});
	}

	/** @return JSONResponse {revision, reference, expiresAt} of issuing one reference for the selected occurrence */
	#[NoAdminRequired]
	public function create(): JSONResponse {
		return $this->route->run('', function (string $actor): Closure {
			[$revision, $selection] = [$this->read->revision(), $this->read->occurrenceSelection()];
			return fn (): array => $this->references->issue($actor, $revision, $selection);
		});
	}

	/**
	 * @param string $ref one of the owner's live references
	 * @return JSONResponse {revision, changed} of revoking it
	 */
	#[NoAdminRequired]
	public function destroy(string $ref): JSONResponse {
		return $this->route->run('', function (string $actor) use ($ref): Closure {
			$revision = $this->read->revision();
			return fn (): array => $this->references->revoke($actor, $revision, $ref);
		});
	}
}
