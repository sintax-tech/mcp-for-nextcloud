<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Controller;

use OCA\Mcp\Mcp\Confirmation\ConfirmationPolicies;
use OCA\Mcp\Mcp\Confirmation\ConfirmationPolicy;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/** Admin-only policy management. The Nextcloud middleware enforces admin access and CSRF. */
final class ConfirmationPoliciesController extends Controller {
	/** @param string $appName app ID @param IRequest $request HTTP request @param ConfirmationPolicies $policies store */
	public function __construct(string $appName, IRequest $request, private ConfirmationPolicies $policies) {
		parent::__construct($appName, $request);
	}

	/** @return JSONResponse current rules */
	public function index(): JSONResponse {
		return new JSONResponse(['policies' => (object)$this->policies->all()]);
	}

	/** @return JSONResponse created rule or an invalid input error */
	public function create(): JSONResponse {
		try {
			$policy = ConfirmationPolicy::fromArray($this->request->getParams());
		} catch (\InvalidArgumentException) {
			return new JSONResponse(['error' => 'Invalid policy'], Http::STATUS_BAD_REQUEST);
		}
		return new JSONResponse(['id' => $this->policies->add($policy), 'policy' => $policy], Http::STATUS_CREATED);
	}

	/** @param string $id rule to remove @return JSONResponse revocation result */
	public function revoke(string $id): JSONResponse {
		$this->policies->revoke($id);
		return new JSONResponse(['revoked' => true]);
	}

	/** @return JSONResponse revocation by body ID, including IDs that cannot be represented in a route segment */
	public function revokeById(): JSONResponse {
		$id = $this->request->getParam('id');
		if (!is_string($id)) {
			return new JSONResponse(['error' => 'Invalid policy'], Http::STATUS_BAD_REQUEST);
		}
		return $this->revoke($id);
	}
}
