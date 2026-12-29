<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Modules\Tables\Presentation\NodeShareText;
use OCA\Mcp\Modules\Tables\Writing\SchemaRequest;

/** Binds an explicit patch to an existing user/group share and verifies the untouched permission bits too. */
final class UpdateShareAction implements SchemaAction {
	/** @param NodeShareAccess $access Scoped native share state. @param SchemaServices $services One native write.
	 * @param SchemaSharePolicy $policy Nextcloud's share restrictions for permission increases. */
	public function __construct(private NodeShareAccess $access, private SchemaServices $services, private SchemaSharePolicy $policy) {}

	/** {@inheritDoc} */
	public function name(): string { return 'update_share'; }
	/** {@inheritDoc} */
	public function operation(): string { return 'share'; }
	/** {@inheritDoc} */
	public function notes(): array { return [NodeShareText::manageNotice(), NodeShareText::directNotice()]; }

	/** {@inheritDoc} */
	public function prepare(array $args, string $uid, string $profile): array {
		if ($args['patch'] === []) SchemaRequest::invalid('patch');
		$state = $this->access->managed($args, $uid);
		$before = $state['share'];
		$after = $before;
		$after['permissions'] = array_replace($before['permissions'], $args['patch']);
		$increase = array_diff_assoc($after['permissions'], $before['permissions']);
		$shared = in_array(true, $increase, true);
		if ($shared) $this->policy->check($before['recipient'], $uid);
		return ['arguments' => $args, 'target' => $state['target'], 'before' => $before, 'after' => $after,
			'preserved' => ['revision' => $state['revision']], 'version' => $this->services->version(), 'profile' => $profile,
			'shared' => $shared, 'noop' => $after === $before];
	}

	/** {@inheritDoc} */
	public function apply(array $prepared, string $uid): ?int {
		$args = $prepared['arguments'];
		$share = $this->services->get('shares', $uid)->updatePermission($args['share_id'], $args['patch']);
		return (int)$share->getId();
	}

	/** {@inheritDoc} */
	public function observe(array $prepared, ?int $returned, string $uid): array {
		return $this->access->managed($prepared['arguments'], $uid)['share'];
	}
}
