<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Integration;

use OCA\Forms\Constants;
use OCA\Mcp\Mcp\Activity\FormsActivityLink;

/** Resolves only the authenticated editor, using the current Forms permission and hash. */
final class NativeActivityLink implements FormsActivityLink {
	/** @param FormsServices $forms Current session and native Forms services.
	 * @param FormDirectLinks $links Authenticated native routes. */
	public function __construct(private FormsServices $forms, private FormDirectLinks $links) {}

	/** {@inheritDoc} */
	public function url(string $actor, int $id): ?string {
		$service = $this->forms->open($actor)['service'];
		$form = NativeFormReader::read($service, $id);
		$permissions = $service->getPermissions($form);
		return in_array(Constants::PERMISSION_EDIT, $permissions, true)
			? ($this->links->of($form, $service, $permissions)['edit'] ?? null) : null;
	}
}
