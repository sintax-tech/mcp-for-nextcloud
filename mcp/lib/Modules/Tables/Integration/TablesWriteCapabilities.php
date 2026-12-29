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
	private const OPERATIONS = ['tables.native_schema_api' => 'schema', 'tables.native_sharing_api' => 'share'];

	/**
	 * @param IAppManager $apps Installation state.
	 * @param LoggerInterface $logger Diagnostic warning logger.
	 * @param int|null $major Test seam; otherwise public NC version.
	 * @param \Closure|null $probe Test seam for a single native member.
	 */
	public function __construct(private IAppManager $apps, private LoggerInterface $logger, private ?int $major = null, private ?\Closure $probe = null) {}
	/** @return list<string> Installation-wide keys, never actor grants. */
	public function keys(): array { return array_keys(self::OPERATIONS); }
	/** @return string|null Native family proven by source comparisons; unknown/prerelease versions stay closed. */
	public function profile(): ?string {
		return SchemaVersionFamily::of((string)$this->apps->getAppVersion('tables'), $this->serverMajor());
	}
	/** {@inheritDoc} */
	public function capabilityReason(): ?array {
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
		$profile = $this->profile();
		return $profile !== null && $this->matchesProfile($key, $profile);
	}

	/**
	 * @param string $key Known capability key.
	 * @param string $profile Proven source profile.
	 * @return bool Whether the native surface matches this operation.
	 */
	private function matchesProfile(string $key, string $profile): bool {
		$members = SchemaApiShape::members($profile);
		if ($members === []) return false;
		foreach ($members as $entry) {
			$isShare = str_contains($entry[0], 'Share');
			$common = SchemaViewShape::common($entry[0]) || str_contains($entry[0], 'PermissionsService') || in_array($entry[0], [
				'OCA\\Tables\\Db\\Table', 'OCA\\Tables\\Db\\View', 'OCA\\Tables\\Db\\TableMapper', 'OCA\\Tables\\Db\\ViewMapper', 'OCA\\Tables\\Db\\ContextMapper'], true);
			if ($key === 'tables.native_schema_api' && $isShare) continue;
			if ($key === 'tables.native_sharing_api' && !$isShare && !$common) continue;
			if (!($this->probe !== null ? ($this->probe)($entry) : SchemaApiShape::matches($entry))) return false;
		}
		return true;
	}
}
