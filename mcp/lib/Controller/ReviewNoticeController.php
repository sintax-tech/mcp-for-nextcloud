<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Controller;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\Review\ReviewNoticeStore;
use OCA\Mcp\Settings\Review\ReviewNotices;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Admin JSON API that dismisses one review notice of the admin page. Admin-only and CSRF-protected by Nextcloud's
 * defaults. Dismissing changes no permission: it only hides the list once the administrator reviewed it.
 */
final class ReviewNoticeController extends Controller {
	/**
	 * @param string $appName app id
	 * @param IRequest $request native request
	 * @param ReviewNoticeStore $store stored notices
	 */
	public function __construct(string $appName, IRequest $request, private ReviewNoticeStore $store) {
		parent::__construct($appName, $request);
	}

	/**
	 * @param string $id notice id from the route
	 * @return JSONResponse {dismissed: true}, 404 for an id the page never shows, or 503 when the policy storage is busy
	 */
	public function dismiss(string $id): JSONResponse {
		if (!in_array($id, ReviewNotices::IDS, true)) {
			return new JSONResponse(['error' => 'Not found'], Http::STATUS_NOT_FOUND);
		}
		try {
			$this->store->dismiss($id);
		} catch (PolicyUnavailable) {
			return new JSONResponse(['error' => 'Unavailable'], Http::STATUS_SERVICE_UNAVAILABLE);
		}
		return new JSONResponse(['dismissed' => true]);
	}
}
