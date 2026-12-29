<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Presentation\ApplicationMessages;
use OCA\Mcp\Modules\Tables\TablesSessionGuard;
use OCP\App\IAppManager;
use OCP\AppFramework\Db\DoesNotExistException;

/** Actor-bound native reads and the single application mutation. */
final class ApplicationNative {
	/**
	 * @param TablesServices $tables Enabled native context resolver.
	 * @param SchemaServices $services Fresh native permission and share resolvers.
	 * @param TablesSessionGuard $session Authenticated actor check.
	 * @param IAppManager $apps Installed icon assets.
	 * @param TableQueryScope $queries Scope of view relations.
	 */
	public function __construct(private TablesServices $tables, private SchemaServices $services,
		private TablesSessionGuard $session, private IAppManager $apps, private TableQueryScope $queries) {}

	/** @param string $uid Caller. @return object Native ContextService for the pinned installation. */
	private function contexts(string $uid): object {
		$this->session->assertCaller($uid);
		if ($this->tables->version() !== ApplicationApi::VERSION) throw new ToolFailure(ApplicationMessages::refused());
		return $this->tables->contextService($uid);
	}

	/** @param string $uid Caller. @return list<array> Native visibility projection for the actor. */
	public function list(string $uid): array {
		return SchemaNativeCalls::run(fn (): array => array_map(static fn (object $context): array => $context->jsonSerialize(),
			array_values($this->contexts($uid)->findAll($uid))));
	}

	/** @param int $id Context ID. @param string $uid Caller. @return array Actor-visible native context metadata. */
	public function read(int $id, string $uid): array {
		return SchemaNativeCalls::run(fn (): array => $this->contexts($uid)->findById($id, $uid)->jsonSerialize());
	}

	/** @param string $uid Caller. @return object The fresh native permission service. */
	private function permissions(string $uid): object {
		return SchemaNativeCalls::run(fn (): object => $this->services->get('permissions', $uid));
	}

	/** @param string $kind Table or view. @param string $uid Caller. @return int Native node kind. */
	private function nodeType(string $kind, string $uid): int {
		return SchemaNativeCalls::run(fn (): int => $this->services->nodeType($kind, $uid));
	}

	/** @param int $id Existing application. @param string $uid Caller. @return bool Native management permission. */
	public function managesApplication(int $id, string $uid): bool {
		return SchemaNativeCalls::run(fn (): bool => $this->permissions($uid)->canManageContextById($id, $uid));
	}

	/** @param array $item Typed table or view identity. @param string $uid Caller. @return bool Native management permission. */
	public function managesItem(array $item, string $uid): bool {
		return SchemaNativeCalls::run(fn (): bool => $this->permissions($uid)->canManageNodeById(
			$this->nodeType($item['type'], $uid), $item['id'], $uid));
	}

	/** @param array $item Typed table or view identity. @param string $uid Caller. @return bool Native read permission. */
	public function readsItem(array $item, string $uid): bool {
		return SchemaNativeCalls::run(fn (): bool => $this->permissions($uid)->canAccessNodeById(
			$this->nodeType($item['type'], $uid), $item['id'], $uid));
	}

	/**
	 * @param array $item Already admitted table or view.
	 * @param string $uid Caller.
	 * @param bool $checkRelations Check the view's relation columns and rules for a restricted write.
	 * @return array{title:string,owner:string}|null Native metadata, or null for a missing mapper row.
	 */
	public function itemMetadata(array $item, string $uid, bool $checkRelations = false): ?array {
		return SchemaNativeCalls::run(function () use ($item, $uid, $checkRelations): ?array {
			$view = $item['type'] === 'view';
			try {
				$node = $this->services->get($view ? 'viewMapper' : 'tableMapper', $uid)->find($item['id']);
				$table = $view ? $this->services->get('tableMapper', $uid)->find($node->getTableId()) : $node;
			} catch (DoesNotExistException) {
				return null;
			}
			if ($view && $checkRelations) {
				$this->queries->view($uid, $item['id']);
				$this->queries->columns($uid, (array)$node->getColumnIds());
			}
			return ['title' => (string)$node->getTitle(), 'owner' => (string)$table->getOwnership()];
		});
	}

	/**
	 * @param int $id Already authorized context.
	 * @param string $uid Manager.
	 * @return list<array{kind:string,recipient:string,label:string}> Native account and group shares.
	 */
	public function audience(int $id, string $uid): array {
		return SchemaNativeCalls::run(function () use ($id, $uid): array {
			$rows = [];
			foreach ($this->services->get('shares', $uid)->findAll('context', $id, $uid) as $share) {
				$row = $share->jsonSerialize();
				// The native query admits both the receiving accounts/groups and the senders.
				if (in_array($row['receiverType'], ['user', 'group'], true)) {
					$kind = (string)$row['receiverType'];
					$recipient = (string)$row['receiver'];
					$rows[$kind . ':' . $recipient] = ['kind' => $kind, 'recipient' => $recipient,
						'label' => (string)$row['receiverDisplayName']];
				}
				$sender = (string)$row['sender'];
				if ($sender !== '') $rows['user:' . $sender] ??= ['kind' => 'user', 'recipient' => $sender, 'label' => ''];
			}
			ksort($rows, SORT_STRING);
			return array_values($rows);
		});
	}

	/** @param string $icon Exact native icon name. @return void */
	public function checkIcon(string $icon): void {
		if (!preg_match('/\A[a-zA-Z0-9-]{1,64}\z/D', $icon)
			|| !is_file($this->apps->getAppPath('tables') . '/img/material/' . $icon . '.svg')) {
			throw new ToolFailure(ApplicationMessages::icon());
		}
	}

	/**
	 * @param int|null $id Existing authorized context, or null to create.
	 * @param array $metadata Only explicitly supplied settings for update.
	 * @param list<array>|null $nodes Full reviewed native list or null to leave nodes and pages untouched.
	 * @param string $uid Caller.
	 * @return int ID returned by the single native mutation.
	 */
	public function write(?int $id, array $metadata, ?array $nodes, string $uid): int {
		$service = SchemaNativeCalls::run(fn (): object => $this->contexts($uid));
		// The pinned native service may change items before returning an error.
		$result = $id === null
			? $service->create($metadata['name'], $metadata['icon'], $metadata['description'], $nodes ?? [], $uid, 0)
			: $service->update($id, $uid, $metadata['name'] ?? null, $metadata['icon'] ?? null, $metadata['description'] ?? null, $nodes);
		return $result->getId();
	}
}
