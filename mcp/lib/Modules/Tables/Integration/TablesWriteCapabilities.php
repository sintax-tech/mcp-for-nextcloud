<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Access\Grants\TablesAvailability;
use OCA\Mcp\Mcp\Tools\CapabilityProbe;
use OCA\Mcp\Platform\Compat\AppEnablement;
use OCP\App\IAppManager;
use OCP\Util;
use Psr\Log\LoggerInterface;
use Throwable;

/** Evidence-bounded version families plus complete consumed API introspection. */
class TablesWriteCapabilities implements CapabilityProbe, TablesAvailability {
	/** @var array<string,string> Map each probed API to its grant operation. */
	private const OPERATIONS = ['tables.native_schema_api' => 'schema', 'tables.native_sharing_api' => 'share', self::DELETION => 'delete'];

	/** Capability of tables_delete_row and tables_delete_view. */
	public const DELETION = 'tables.native_deletion_api';

	/** Capability of tables_create_rows: the native count and the validators a list needs before its first write. */
	public const ROW_BATCH = 'tables.row_batch_api';

	/** @var array{code:string, operations:list<string>, tools:list<string>} It hides one tool; the create operation stays usable. */
	private const ROW_BATCH_MISSING = ['code' => 'tables_row_batch_api', 'operations' => [], 'tools' => ['tables_create_rows']];

	/** @var list<array{0:string, 1:string, 2:list<array{name:string, type:string, optional:bool}>, 3:string}> Native counts of the total of tables_list_rows. */
	public const TOTAL_MEMBERS = [
		['OCA\\Tables\\Service\\RowService', 'getRowsCount', [['name' => 'tableId', 'type' => 'int', 'optional' => false]], 'int'],
		['OCA\\Tables\\Service\\RowService', 'getViewRowsCount', [['name' => 'view', 'type' => 'OCA\\Tables\\Db\\View', 'optional' => false],
			['name' => 'userId', 'type' => 'string', 'optional' => false]], 'int'],
		['OCA\\Tables\\Db\\ViewMapper', 'find', [['name' => 'id', 'type' => 'int', 'optional' => false]], 'OCA\\Tables\\Db\\View'],
	];

	/** @var list<array{0:string, 1:string, 2:list<array{name:string, type:string, optional:bool}>, 3:string}> Native members of a list, equal from Tables 2.2.2 to 2.5.0. */
	private const ROW_BATCH_MEMBERS = [
		['OCA\\Tables\\Service\\RowService', 'getRowsCount', [['name' => 'tableId', 'type' => 'int', 'optional' => false]], 'int'],
		['OCA\\Tables\\Service\\PermissionsService', 'canReadRowsByElementId', [['name' => 'elementId', 'type' => 'int', 'optional' => false],
			['name' => 'nodeType', 'type' => 'string', 'optional' => false], ['name' => 'userId', 'type' => '?string', 'optional' => true]], 'bool'],
		['OCA\\Tables\\Helper\\ColumnsHelper', 'getColumnBusinessObject', [['name' => 'column', 'type' => 'OCA\\Tables\\Db\\Column', 'optional' => false]],
			'OCA\\Tables\\Service\\ColumnTypes\\IColumnTypeBusiness'],
		['OCA\\Tables\\Service\\ColumnTypes\\TextLineBusiness', 'validateValue', [['name' => 'value', 'type' => 'mixed', 'optional' => false],
			['name' => 'column', 'type' => 'OCA\\Tables\\Db\\Column', 'optional' => false], ['name' => 'userId', 'type' => 'string', 'optional' => false],
			['name' => 'tableId', 'type' => 'int', 'optional' => false], ['name' => 'rowId', 'type' => '?int', 'optional' => false]], 'void'],
	];

	/**
	 * @param IAppManager $apps Installation state.
	 * @param LoggerInterface $logger Diagnostic warning logger.
	 * @param int|null $major Test seam; otherwise public NC version.
	 * @param \Closure|null $probe Test seam for a single native member.
	 */
	public function __construct(private IAppManager $apps, private LoggerInterface $logger, private ?int $major = null, private ?\Closure $probe = null) {}
	/** @return list<string> Installation-wide keys, never actor grants. */
	public function keys(): array { return [...array_keys(self::OPERATIONS), self::ROW_BATCH, ShareAccessApi::LIST, ShareAccessApi::UPDATE, ApplicationApi::KEY]; }
	/** @return string|null Native family proven by source comparisons; unknown/prerelease versions stay closed. */
	public function profile(): ?string {
		return SchemaVersionFamily::of((string)$this->apps->getAppVersion('tables'), $this->serverMajor());
	}
	/** {@inheritDoc} */
	public function capabilityReason(): ?array {
		$reason = $this->operationsReason();
		$application = $this->applicationReason();
		if ($application !== null) {
			if ($reason === null) {
				$reason = $application;
			} else {
				$reason['operations'][] = 'apps';
				$reason['also'] = ['code' => $application['code'], 'tools' => ApplicationApi::TOOLS];
			}
		}
		try {
			$version = (string)$this->apps->getAppVersion('tables');
			if (AppEnablement::forAnyone($this->apps, 'tables') && $this->profile() !== null) {
				$tools = [];
				foreach ([ShareAccessApi::LIST => 'tables_list_shares', ShareAccessApi::UPDATE => 'tables_update_share'] as $key => $tool) {
					if (!$this->supports($key)) $tools[] = $tool;
				}
				if ($tools !== []) {
					$access = ['code' => $version === ShareAccessApi::VERSION ? 'tables_share_access_api' : 'tables_share_access_version', 'tools' => $tools];
					$reason = self::withTools($reason, $access);
				}
			}
		} catch (Throwable) {
			$access = ['code' => 'tables_share_access_api', 'tools' => ['tables_list_shares', 'tables_update_share']];
			$reason = self::withTools($reason, $access);
		}
		try {
			if (!AppEnablement::forAnyone($this->apps, 'tables') || (string)$this->apps->getAppVersion('tables') === '' || $this->supports(self::ROW_BATCH)) return $reason;
		} catch (Throwable) {
			// An installation that cannot be inspected hides the tool too, so it is named like a missing member.
		}
		if ($reason === null) return self::ROW_BATCH_MISSING;
		return self::withTools($reason, array_diff_key(self::ROW_BATCH_MISSING, ['operations' => true]));
	}

	/**
	 * @param array|null $reason Capability reasons already collected.
	 * @param array{code:string,tools:list<string>} $missing Additional conditional tools.
	 * @return array All relevant reasons shown by the inspector.
	 */
	private static function withTools(?array $reason, array $missing): array {
		if ($reason === null) return $missing + ['operations' => []];
		if (!isset($reason['also'])) return $reason + ['also' => $missing];
		if (!isset($reason['tools'])) return $reason + ['tools' => $missing['tools'], 'toolReason' => $missing['code']];
		$reason['additional'][] = $missing;
		return $reason;
	}

	/** @return array<string,mixed>|null Diagnostic specific to the application API. */
	private function applicationReason(): ?array {
		try {
			if (!AppEnablement::forAnyone($this->apps, 'tables')) return null;
			$version = (string)$this->apps->getAppVersion('tables');
			if ($version === '' || $this->supports(ApplicationApi::KEY)) return null;
			$code = ApplicationApi::supports($version, $this->serverMajor()) ? 'tables_application_api' : 'tables_application_version';
		} catch (Throwable $failure) {
			$this->logger->warning('The Tables application API could not be confirmed.', ['exception' => $failure]);
			$code = 'tables_application_api';
		}
		return ['code' => $code, 'operations' => ['apps'], 'tools' => ApplicationApi::TOOLS];
	}

	/** @return array<string, mixed>|null Why schema, sharing or deletion tools are unavailable, or null. */
	private function operationsReason(): ?array {
		try {
			if (!AppEnablement::forAnyone($this->apps, 'tables')) return null;
			$version = (string)$this->apps->getAppVersion('tables');
			if ($version === '') return null;
			$major = $this->serverMajor();
			$profile = SchemaVersionFamily::of($version, $major);
			if ($profile === null) {
				return [
					'code' => 'tables_version',
					'version' => $version,
					'supportedVersions' => SchemaVersionFamily::supportedVersions($major),
					'operations' => array_values(self::OPERATIONS),
				];
			}
		} catch (Throwable $error) {
			return $this->unknownReason(array_values(self::OPERATIONS), $error);
		}

		$unconfirmed = [];
		$error = null;
		foreach (self::OPERATIONS as $key => $operation) {
			try {
				if ($this->matchesProfile($key, $profile)) continue;
			} catch (Throwable $failure) {
				$error ??= $failure;
			}
			$unconfirmed[] = $operation;
		}
		return $unconfirmed === [] ? null : $this->unknownReason($unconfirmed, $error);
	}

	/**
	 * @param list<string> $operations Operations whose native API could not be confirmed.
	 * @param Throwable|null $error Failed inspection, if any.
	 * @return array{code:string,operations:list<string>} Diagnostic limited to the affected operations.
	 */
	private function unknownReason(array $operations, ?Throwable $error): array {
		$context = ['operations' => $operations];
		if ($error !== null) $context['exception'] = $error;
		$this->logger->warning('The Tables app compatibility could not be confirmed.', $context);
		return ['code' => 'tables_capability_unknown', 'operations' => $operations];
	}

	/** @return int Installed Nextcloud major. */
	private function serverMajor(): int {
		return $this->major ?? (int)Util::getVersion()[0];
	}
	/**
	 * @param string $key Known capability key.
	 * @return bool All native members fit, with no services/database/session constructed.
	 */
	public function supports(string $key): bool {
		if (!in_array($key, $this->keys(), true) || !AppEnablement::forAnyone($this->apps, 'tables')) return false;
		if ($key === ApplicationApi::KEY) {
			return ApplicationApi::supports((string)$this->apps->getAppVersion('tables'), $this->serverMajor())
				&& $this->hasAll(ApplicationApi::members()) && ($this->probe !== null || ApplicationApi::pinned());
		}
		if ($key === self::ROW_BATCH) return $this->hasAll(self::ROW_BATCH_MEMBERS);
		if (in_array($key, [ShareAccessApi::LIST, ShareAccessApi::UPDATE], true)) {
			return $this->apps->getAppVersion('tables') === ShareAccessApi::VERSION
				&& $this->profile() !== null && ($this->probe !== null || ShareAccessApi::pinned($key))
				&& $this->hasAll(ShareAccessApi::members($key))
				&& $this->matchesProfile('tables.native_sharing_api', $this->profile());
		}
		$profile = $this->profile();
		return $profile !== null && $this->matchesProfile($key, $profile);
	}

	/** @return bool Whether the native counts are the ones read in the proven versions; not a capability, since the total is optional. */
	public function countsRows(): bool { return $this->profile() !== null && $this->hasAll(self::TOTAL_MEMBERS); }

	/**
	 * @param string $key Known capability key.
	 * @param string $profile Proven source profile.
	 * @return bool Whether the native surface matches this operation.
	 */
	private function matchesProfile(string $key, string $profile): bool {
		if ($key === self::DELETION) return $this->hasAll(DeletionApiShape::MEMBERS);
		$members = SchemaApiShape::members($profile);
		if ($members === []) return false;
		foreach ($members as $entry) {
			$isShare = str_contains($entry[0], 'Share');
			$common = SchemaViewShape::common($entry[0]) || str_contains($entry[0], 'PermissionsService') || in_array($entry[0], [
				'OCA\\Tables\\Db\\Table', 'OCA\\Tables\\Db\\View', 'OCA\\Tables\\Db\\TableMapper', 'OCA\\Tables\\Db\\ViewMapper', 'OCA\\Tables\\Db\\ContextMapper'], true);
			if ($key === 'tables.native_schema_api' && $isShare) continue;
			if ($key === 'tables.native_sharing_api' && !$isShare && !$common) continue;
			if (!$this->hasAll([$entry])) return false;
		}
		return true;
	}

	/** @param list<array<int, mixed>> $members Native members with their proven signature. @return bool Whether every one is there unchanged. */
	private function hasAll(array $members): bool {
		foreach ($members as $entry) {
			if (!($this->probe !== null ? ($this->probe)($entry) : SchemaApiShape::matches($entry))) return false;
		}
		return true;
	}
}
