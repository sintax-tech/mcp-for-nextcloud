<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCP\App\IAppManager;
use OCP\IUserManager;
use Psr\Container\ContainerInterface;

/**
 * The Tables services with new permission, table, view and column readers on every call. The shared ones remember what they
 * read for the whole request, so a list of rows written one after the other would never notice that the table, its
 * columns or the access of the user changed in between. The memberships of a user stay cached by the server itself.
 */
final class FreshTablesServices extends TablesServices {
	/**
	 * @param IAppManager $appManager app enablement
	 * @param ContainerInterface $container native app container
	 * @param IUserManager $userManager resolves the actor
	 * @param SchemaServices $readers builds native readers that remember nothing
	 */
	public function __construct(IAppManager $appManager, ContainerInterface $container, IUserManager $userManager, private SchemaServices $readers) {
		parent::__construct($appManager, $container, $userManager);
	}

	/** {@inheritDoc} */
	public function permissionsService(string $userId): object {
		return $this->readers->get('permissions', $userId);
	}

	/** {@inheritDoc} */
	public function columnMapper(string $userId): object {
		return $this->readers->get('columnMapper', $userId);
	}

	/** {@inheritDoc} */
	public function viewMapper(string $userId): object {
		return $this->readers->get('viewMapper', $userId);
	}

	/** {@inheritDoc} */
	public function tableMapper(string $userId): object {
		return $this->readers->get('tableMapper', $userId);
	}
}
