<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Checking\TableReferences;
use OCA\Mcp\Modules\Tables\Presentation\NodeShareText;
use OCA\Mcp\Platform\FileAccess\CommonMessages;

/** Authorizes node and share reads before reducing native objects to a public projection. */
final class NodeShareAccess {
	/** @param SchemaServices $services Request-bound Tables services. @param SchemaTargetReader $managed Scoped manage gate.
	 * @param TableReferences $references MCP scope. @param NodeAudience $audience Reused native share and application readers. */
	public function __construct(private SchemaServices $services, private SchemaTargetReader $managed,
		private TableReferences $references, private NodeAudience $audience) {}

	/** @param string $type Table or view. @param int $id Node ID. @param string $uid Authenticated actor.
	 * @return array<string,mixed> Visible direct shares and accessible applications, with link status available to managers. */
	public function list(string $type, int $id, string $uid): array {
		SchemaScopeCalls::check(fn () => $this->references->require($uid, $type, $id));
		$node = SchemaNativeCalls::run(fn (): object => $this->services->get($type . 'Mapper', $uid)->find($id));
		$policy = $this->services->get('permissions', $uid);
		$read = SchemaNativeCalls::run(fn (): bool => $type === 'view' ? $policy->canAccessView($node, $uid)
			: $policy->canReadColumnsByTableId($id, $uid));
		if (!$read) throw new ToolFailure(CommonMessages::notFound());
		$shares = [];
		$public = SchemaNativeCalls::run(fn (): bool => $policy->canManageElementById($id, $type, $uid)) ? false : null;
		foreach ($this->audience->directShares($type, $id, $uid) as $share) {
			if (!$this->belongs($share, $type, $id) || !SchemaNativeCalls::run(fn (): bool => $policy->canReadShare($share, $uid))) continue;
			$kind = (string)$share->getReceiverType();
			if ($kind === 'link') {
				if ($public !== null) $public = true;
			} elseif (in_array($kind, ['user', 'group', 'circle', 'remote'], true)) {
				$shares[] = NodeShareText::display(self::snapshot($share) + ['recipientName' => (string)$share->getReceiverDisplayName()]);
			}
		}
		usort($shares, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
		return ['target' => NodeShareText::display($this->target($node, $type)), 'shares' => $shares, 'publicLink' => $public,
			'applications' => array_map(NodeShareText::display(...), $this->audience->visibleApplications($type, $id, $uid)),
			'notice' => NodeShareText::directNotice()];
	}

	/** @param array<string,mixed> $args Exact target and share ID. @param string $uid Authenticated manager.
	 * @return array{target:array<string,mixed>,share:array<string,mixed>,owner:string,revision:string} Bound direct share, with no secret fields. */
	public function managed(array $args, string $uid): array {
		$type = $args['node_type'];
		$id = $args['node_id'];
		$node = $this->managed->target($type, $id, $uid);
		$share = $this->boundShare($args, $uid);
		$target = $this->target($node, $type);
		$table = $type === 'table' ? $node : SchemaNativeCalls::run(fn (): object =>
			$this->services->get('tableMapper', $uid)->find($target['tableId']));
		return ['target' => $target, 'share' => self::snapshot($share), 'owner' => (string)$table->getOwnership(),
			'revision' => (string)$share->getLastEditAt()];
	}

	/** @param array<string,mixed> $args Bound target and share. @param string $uid Actor.
	 * @return array<string,mixed> Native readback after reducing the actor's own share; native canReadShare still applies. */
	public function afterSelfReduction(array $args, string $uid): array {
		SchemaScopeCalls::check(fn () => $this->references->require($uid, $args['node_type'], $args['node_id']));
		return self::snapshot($this->boundShare($args, $uid));
	}

	/** @param array<string,mixed> $args Authorized target and requested share. @param string $uid Actor. @return object Bound native share. */
	private function boundShare(array $args, string $uid): object {
		$share = SchemaNativeCalls::run(fn (): object => $this->services->get('shares', $uid)->find($args['share_id']));
		if (!$this->belongs($share, $args['node_type'], $args['node_id']) || (int)$share->getId() !== $args['share_id']
			|| !in_array($share->getReceiverType(), ['user', 'group'], true)) {
			throw new ToolFailure(CommonMessages::notFound());
		}
		return $share;
	}

	/** @param object $share Native record. @param string $type Authorized type. @param int $id Authorized node ID.
	 * @return bool Whether this share belongs to the exact resource. */
	private function belongs(object $share, string $type, int $id): bool {
		return $share->getNodeType() === $type && (int)$share->getNodeId() === $id;
	}

	/** @param object $node Authorized native node. @param string $type Table or view. @return array{id:int,type:string,title:string,tableId:int} Exact identity. */
	private function target(object $node, string $type): array {
		$id = (int)$node->getId();
		return ['id' => $id, 'type' => $type, 'title' => (string)$node->getTitle(), 'tableId' => $type === 'table' ? $id : (int)$node->getTableId()];
	}

	/** @param object $share Native entity. @return array<string,mixed> Whitelist excludes tokens, passwords and public URLs. */
	private static function snapshot(object $share): array {
		$permissions = [
			'read' => (bool)$share->getPermissionRead(),
			'create' => (bool)$share->getPermissionCreate(),
			'update' => (bool)$share->getPermissionUpdate(),
			'delete' => (bool)$share->getPermissionDelete(),
			'manage' => (bool)$share->getPermissionManage(),
		];
		return ['id' => (int)$share->getId(), 'recipient' => ['type' => (string)$share->getReceiverType(),
			'id' => (string)$share->getReceiver()], 'permissions' => $permissions, 'effectivePermissions' => NodeShareText::effective($permissions)];
	}
}
