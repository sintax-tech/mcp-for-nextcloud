<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Controller;

use OCA\Mcp\Access\Grants\Migration\GrantFoldGate;
use OCA\Mcp\Access\Grants\Migration\GrantFoldRunner;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use Throwable;

/** Retries pending grant folds through the admin settings, with Nextcloud's admin and CSRF requirements. */
final class GrantFoldController extends Controller {
	/**
	 * @param string $appName app id
	 * @param IRequest $request native request
	 * @param GrantFoldRunner $runner the same command the upgrade repair invokes
	 * @param GrantFoldGate $gate the registered folds
	 * @param LoggerInterface $logger operational failure details
	 */
	public function __construct(
		string $appName,
		IRequest $request,
		private GrantFoldRunner $runner,
		private GrantFoldGate $gate,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	/** @return JSONResponse success, or 503 if the migration still cannot be applied */
	public function retry(): JSONResponse {
		try {
			$this->runner->resume($this->gate->folds());
		} catch (Throwable $e) {
			$this->logger->error('Could not apply the MCP permission migration', ['exception' => $e]);
			return new JSONResponse(['error' => 'Unavailable'], Http::STATUS_SERVICE_UNAVAILABLE);
		}
		return new JSONResponse(['applied' => true]);
	}
}
