<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Presentation\{NodeShareText, SchemaMessages};
use OCA\Mcp\Modules\Tables\Writing\SchemaRequest;

/** Binds an explicit patch to an existing user/group share and verifies the untouched permission bits too. */
final class UpdateShareAction implements SchemaActionDetails {
	/** @param NodeShareAccess $access Scoped native share state. @param SchemaServices $services One native write.
	 * @param SchemaSharePolicy $policy Nextcloud's share restrictions for permission increases. */
	public function __construct(private NodeShareAccess $access, private SchemaServices $services, private SchemaSharePolicy $policy) {}

	/** {@inheritDoc} */
	public function name(): string { return 'update_share'; }
	/** {@inheritDoc} */
	public function operation(): string { return 'share'; }
	/** {@inheritDoc} */
	public function notes(): array { return [NodeShareText::manageNotice(), NodeShareText::effectiveNotice()]; }

	/** {@inheritDoc} */
	public function capability(): string { return ShareAccessApi::UPDATE; }
	/** {@inheritDoc} */
	public function unverifiedMessage(): string { return NodeShareText::uncertain(); }

	/** {@inheritDoc} */
	public function planDetails(array $prepared): array {
		$notes = $this->notes();
		$selfReduction = $prepared['selfReduction'] ?? false;
		if ($selfReduction) $notes[] = NodeShareText::selfReduction();
		if ($prepared['manageReduction'] ?? false) $notes[] = NodeShareText::applicationsKeepAccess();
		$label = isset($prepared['recipientName']) ? ['recipientName' => $prepared['recipientName']] : [];
		return ['before' => NodeShareText::display($prepared['before'] + $label),
			'after' => NodeShareText::display($prepared['after'] + $label), 'notes' => $notes];
	}

	/** {@inheritDoc} */
	public function planState(array $prepared): array { return ['selfReduction' => $prepared['selfReduction'] ?? false]; }

	/** {@inheritDoc} */
	public function prepare(array $args, string $uid, string $profile): array {
		if ($args['patch'] === []) SchemaRequest::invalid('patch');
		$state = $this->access->managed($args, $uid);
		$before = $state['share'];
		$after = $before;
		$after['permissions'] = array_replace($before['permissions'], $args['patch']);
		$after['effectivePermissions'] = NodeShareText::effective($after['permissions']);
		$changed = array_diff_assoc($after['permissions'], $before['permissions']);
		if (array_diff_assoc($changed, ['manage' => false]) !== [] && $this->policy->disabled($uid)) {
			throw new ToolFailure(NodeShareText::sharingDisabled());
		}
		$increase = in_array(true, $changed, true);
		if ($increase) $this->policy->check($before['recipient'], $uid);
		$owned = $state['owner'] === $uid;
		$manageReduction = ($changed['manage'] ?? null) === false;
		$selfReduction = !$owned && $manageReduction
			&& $this->policy->includesActor($before['recipient'], $uid);
		$name = $this->policy->recipientName($before['recipient']);
		return ['arguments' => $args, 'target' => $state['target'], 'before' => $before, 'after' => $after,
			'preserved' => ['revision' => $state['revision'], 'owner' => $state['owner']], 'version' => $this->services->version(), 'profile' => $profile,
			'shared' => $increase || !$owned, 'sharedMessage' => $owned ? NodeShareText::increaseNotice() : SchemaMessages::shared(),
			'noop' => $changed === [], 'selfReduction' => $selfReduction, 'manageReduction' => $manageReduction, 'recipientName' => $name];
	}

	/** {@inheritDoc} */
	public function apply(array $prepared, string $uid): ?int {
		$args = $prepared['arguments'];
		$share = $this->services->get('shares', $uid)->updatePermission($args['share_id'], $args['patch']);
		return (int)$share->getId();
	}

	/** {@inheritDoc} */
	public function observe(array $prepared, ?int $returned, string $uid): array {
		return $prepared['selfReduction']
			? $this->access->afterSelfReduction($prepared['arguments'], $uid)
			: $this->access->managed($prepared['arguments'], $uid)['share'];
	}
}
