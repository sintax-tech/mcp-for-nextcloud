<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Support;

use OCP\{IAppConfig, IConfig};
use PHPUnit\Framework\Assert;

/** Exact native app configuration restoration, including typed EX documents and absent keys, without logging values. */
final class NativeAppConfigSnapshot {
	/** @var array<string,array{type:int,lazy:bool,sensitive:bool,value:mixed}> Owned pre-scene metadata and logical values. */
	private array $values;
	/** @param IAppConfig $config Official typed native configuration API. @param IConfig $legacy Official setter for legacy mixed values. @param string $app Disposable scene's app. */
	public function __construct(private IAppConfig $config, private IConfig $legacy, private string $app) { $this->values = $this->read(); }

	/** @return void Restore exact type, lazy/sensitive flags and values; prove the complete restoration by digest. */
	public function restore(): void {
		foreach (array_diff($this->config->getKeys($this->app), array_keys($this->values)) as $key) { $this->config->deleteKey($this->app, $key); }
		foreach ($this->values as $key => $saved) {
			if ($this->config->hasKey($this->app, $key, null) && $this->config->getValueType($this->app, $key) !== $saved['type']) {
				$this->config->deleteKey($this->app, $key);
			}
			['type' => $type, 'value' => $value, 'lazy' => $lazy, 'sensitive' => $sensitive] = $saved;
			match ($type) {
				IAppConfig::VALUE_MIXED => $this->legacy->setAppValue($this->app, $key, $value),
				IAppConfig::VALUE_STRING => $this->config->setValueString($this->app, $key, $value, $lazy, $sensitive),
				IAppConfig::VALUE_INT => $this->config->setValueInt($this->app, $key, $value, $lazy, $sensitive),
				IAppConfig::VALUE_FLOAT => $this->config->setValueFloat($this->app, $key, $value, $lazy, $sensitive),
				IAppConfig::VALUE_BOOL => $this->config->setValueBool($this->app, $key, $value, $lazy),
				IAppConfig::VALUE_ARRAY => $this->config->setValueArray($this->app, $key, $value, $lazy, $sensitive),
			};
			$this->config->updateSensitive($this->app, $key, $sensitive);
			$this->config->updateLazy($this->app, $key, $lazy);
		}
		Assert::assertSame(hash('sha256', serialize($this->values)), hash('sha256', serialize($this->read())), 'Native app configuration was not restored exactly');
	}

	/** @return array<string,array{type:int,lazy:bool,sensitive:bool,value:mixed}> Sorted metadata with values read through the matching typed API. */
	private function read(): array {
		$values = [];
		foreach ($this->config->getKeys($this->app) as $key) {
			$details = $this->config->getDetails($this->app, $key);
			$type = $details['type']; $lazy = $details['lazy'];
			$value = match ($type) {
				IAppConfig::VALUE_MIXED => $details['value'],
				IAppConfig::VALUE_STRING => $this->config->getValueString($this->app, $key, '', $lazy),
				IAppConfig::VALUE_INT => $this->config->getValueInt($this->app, $key, 0, $lazy),
				IAppConfig::VALUE_FLOAT => $this->config->getValueFloat($this->app, $key, 0.0, $lazy),
				IAppConfig::VALUE_BOOL => $this->config->getValueBool($this->app, $key, false, $lazy),
				IAppConfig::VALUE_ARRAY => $this->config->getValueArray($this->app, $key, [], $lazy),
			};
			$values[$key] = ['type' => $type, 'lazy' => $lazy, 'sensitive' => $details['sensitive'], 'value' => $value];
		}
		ksort($values);
		return $values;
	}
}
