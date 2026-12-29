<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Activity\Integration;

use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Middleware;
use OCP\IRequest;

/** Activity 34/35 keys its feed ETag on event IDs, even when the actor's live links have changed. */
final class ActivityFeedCache extends Middleware {
	/** @param IRequest $request Current Nextcloud request. */
	public function __construct(private IRequest $request) {}

	/**
	 * @param Controller $controller Controller handling the request.
	 * @param string $methodName Routed method.
	 * @param Response $response Native response.
	 * @return Response Activity feeds are read afresh to recheck authorization of current links.
	 */
	public function afterController($controller, $methodName, Response $response): Response {
		if (!in_array($methodName, ['getDefault', 'getFilter'], true)
			|| preg_match('~\A/apps/activity/api/v2/activity(?:/[^/]+)?/?\z~D', $this->request->getPathInfo()) !== 1) {
			return $response;
		}
		$response->setETag('')->setLastModified(null);
		$headers = array_filter($response->getHeaders(), static fn (string $key): bool =>
			!in_array(strtolower($key), ['etag', 'last-modified', 'cache-control'], true), ARRAY_FILTER_USE_KEY);
		return $response->setHeaders($headers + ['Cache-Control' => 'private, no-store']);
	}
}
