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
	private const OPERATIONS = ['tables.native_schema_api' => 'schema', 'tables.native_sharing_api' => 'share', self::DELETION => 'delete', self::IMPORT => 'import_file'];

	/** Capability of tables_delete_row and tables_delete_view. */
	public const DELETION = 'tables.native_deletion_api';

	/** Capability of tables_import_file. */
	public const IMPORT = 'tables.native_import_api';

	/** Capability of tables_create_rows: the native count and the validators a list needs before its first write. */
	public const ROW_BATCH = 'tables.row_batch_api';

	/** Capability of tables_list_relation_targets and of the relation type of the column tools. */
	public const RELATION = 'tables.relation_column_api';

	/**
	 * Tools that close apart from their operation, by capability. The code ends in _api when a member is missing, and in
	 * _version when the installed version is not one of those listed.
	 *
	 * @var list<array{code:string, version?:list<string>, tools:array<string, string>}>
	 */
	private const TOOL_GROUPS = [
		['code' => 'tables_share_access', 'version' => [ShareAccessApi::VERSION],
			'tools' => [ShareAccessApi::LIST => 'tables_list_shares', ShareAccessApi::UPDATE => 'tables_update_share']],
		['code' => 'tables_row_batch', 'tools' => [self::ROW_BATCH => 'tables_create_rows']],
		['code' => 'tables_relation', 'version' => RelationApiShape::VERSIONS, 'tools' => [self::RELATION => 'tables_list_relation_targets']],
	];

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
	public function keys(): array { return [...array_keys(self::OPERATIONS), ...array_merge(...array_map(array_keys(...), array_column(self::TOOL_GROUPS, 'tools'))), ApplicationApi::KEY]; }
	/** @return string|null Native family proven by source comparisons; unknown/prerelease versions stay closed. */
	public function profile(): ?string {
		return SchemaVersionFamily::of((string)$this->apps->getAppVersion('tables'), $this->serverMajor());
	}
	/** {@inheritDoc} */
	public function capabilityReason(): ?array {
		$reason = $this->operationsReason();
		$own = array_values(array_filter([$this->importReason(), $this->applicationReason()]));
		$reason ??= array_shift($own);
		$hidden = [...$own, ...$this->hiddenTools()];
		if ($reason === null && $hidden !== []) {
			$first = array_shift($hidden);
			$reason = ['code' => $first['code'], 'operations' => [], 'tools' => $first['tools']];
		}
		return $hidden === [] ? $reason : $reason + ['also' => $hidden];
	}

	/** @return list<array{code:string, tools:list<string>}> The tools hidden apart from their operation, each group with its own reason. */
	private function hiddenTools(): array {
		$inspected = false;
		$version = '';
		$profile = null;
		try {
			if (!AppEnablement::forAnyone($this->apps, 'tables') || ($version = (string)$this->apps->getAppVersion('tables')) === '') return [];
			$profile = $this->profile();
			$inspected = true;
		} catch (Throwable) {
			// An installation that cannot be inspected hides the tools too, so they are named like a missing member.
		}
		$hidden = [];
		foreach (self::TOOL_GROUPS as $group) {
			$needs = $group['version'] ?? null;
			// The reason of the operations already says that the whole version is unsupported.
			if ($inspected && $profile === null && $needs !== null) continue;
			$tools = array_values(array_filter($group['tools'], fn (string $key): bool => !$this->answers($key), ARRAY_FILTER_USE_KEY));
			if ($tools === []) continue;
			$fits = !$inspected || $needs === null || in_array($version, $needs, true);
			$hidden[] = ['code' => $group['code'] . ($fits ? '_api' : '_version'), 'tools' => $tools];
		}
		return $hidden;
	}

	/** @param string $key Known capability key. @return bool Whether it is supported; a failed inspection is a no. */
	private function answers(string $key): bool {
		try {
			return $this->supports($key);
		} catch (Throwable) {
			return false;
		}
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

	/** @return array<string, mixed>|null Why schema, sharing, deletion or import tools are unavailable, or null. */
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
			if ($key === self::IMPORT && $profile !== ImportApiShape::PROFILE) continue;
			try {
				if ($this->matchesProfile($key, $profile)) continue;
			} catch (Throwable $failure) {
				$error ??= $failure;
			}
			$unconfirmed[] = $operation;
		}
		return $unconfirmed === [] ? null : $this->unknownReason($unconfirmed, $error);
	}

	/** @return array{code:string,operations:list<string>,tools:list<string>,version:string,supportedVersions:list<string>}|null The releases that have the import, when the other tools work and it is missing. */
	private function importReason(): ?array {
		try {
			if (!AppEnablement::forAnyone($this->apps, 'tables')) return null;
			$version = (string)$this->apps->getAppVersion('tables');
			$major = $this->serverMajor();
			if (in_array(SchemaVersionFamily::of($version, $major), [null, ImportApiShape::PROFILE], true)) return null;
		} catch (Throwable) {
			// The reason of the operations already covers an installation that cannot be inspected.
			return null;
		}
		return [
			'code' => 'tables_import_version', 'operations' => ['import_file'], 'tools' => ['tables_import_file'], 'version' => $version,
			'supportedVersions' => array_values(array_filter(SchemaVersionFamily::supportedVersions($major), static fn (string $known): bool => SchemaVersionFamily::of($known, $major) === ImportApiShape::PROFILE)),
		];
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
		if ($key === self::RELATION) {
			return $profile === RelationApiShape::PROFILE && $this->hasAll(RelationApiShape::MEMBERS) && $this->matchesProfile('tables.native_schema_api', $profile);
		}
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
		if ($key === self::IMPORT) return $profile === ImportApiShape::PROFILE
			&& ($this->probe !== null || ImportSources::pinned((string)$this->apps->getAppVersion('tables'))) && $this->hasAll(ImportApiShape::MEMBERS);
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
