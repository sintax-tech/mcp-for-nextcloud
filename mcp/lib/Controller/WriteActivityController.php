<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Controller;

use OCA\Mcp\Mcp\Activity\WriteActivitySetting;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/** Saves the switch that publishes MCP writes to Activity, in the admin Overview. Nextcloud enforces admin access and CSRF protection. */
final class WriteActivityController extends Controller {
	/**
	 * @param string $appName Nextcloud app ID
	 * @param IRequest $request request providing the JSON body
	 * @param WriteActivitySetting $setting installation-wide switch
	 */
	public function __construct(string $appName, IRequest $request, private WriteActivitySetting $setting) {
		parent::__construct($appName, $request);
	}

	/** @return JSONResponse current enabled state or 400 for a non-boolean value */
	public function update(): JSONResponse {
		$enabled = $this->request->getParam('enabled');
		if (!is_bool($enabled)) {
			return new JSONResponse(['error' => 'Invalid request'], Http::STATUS_BAD_REQUEST);
		}
		$this->setting->setEnabled($enabled);
		return new JSONResponse(['enabled' => $this->setting->enabled()]);
	}
}
