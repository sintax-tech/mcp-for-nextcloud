<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

/** Authorized native metadata entity used by preparation tests, never a gateway double. */
final class SchemaNativeEntity {
	/** @param array<string,mixed> $data Native values. */
	public function __construct(public array $data) {}
	/** @var string|null Settings as stored, when their text is not the compact one. */
	public ?string $storedSettings = null;
	/** @return string Type of a column. */
	public function getType(): string { return $this->data['type'] ?? ''; }
	/** @return array<string,mixed> Decoded settings of a column. */
	public function getCustomSettingsArray(): array { return $this->data['customSettings'] ?? []; }
	/** @return string Settings as stored. */
	public function getCustomSettings(): string { return $this->storedSettings ?? json_encode($this->getCustomSettingsArray(), JSON_THROW_ON_ERROR); }
	/** @param string $settings Encoded settings. @return void */
	public function setCustomSettings(string $settings): void { $this->storedSettings = $settings; $this->data['customSettings'] = json_decode($settings, true, 512, JSON_THROW_ON_ERROR); }
	/** @return void As the native entity, whose changed fields are not followed here. */
	public function resetUpdatedFields(): void {}
	/** @return int Native identifier. */
	public function getId(): int { return $this->data['id']; }
	/** @return int Parent. */
	public function getTableId(): int { return $this->data['tableId'] ?? $this->data['id']; }
	/** @return string Owner. */
	public function getOwnership(): string { return $this->data['ownership'] ?? 'alice'; }
	/** @return string Title. */
	public function getTitle(): string { return $this->data['title'] ?? ''; }
	/** @return string|null Saved filter. */
	public function getFilter(): ?string { return $this->getFilterArray() === [] ? null : json_encode($this->data['filter'], JSON_THROW_ON_ERROR); }
	/** @return string|null Saved sort. */
	public function getSort(): ?string { return null; }
	/** @return array Decoded filter. */
	public function getFilterArray(): array { return $this->data['filter'] ?? []; }
	/** @return array Decoded sort. */
	public function getSortArray(): array { return []; }
	/** @return bool Local node. */
	public function isFederated(): bool { return false; }
	/** @return array<string,mixed> Native snapshot. */
	public function jsonSerialize(): array { return $this->data; }
	/** @return list<int> Visible columns. */
	public function getColumnIds(): array { return array_column($this->data['columnSettings'] ?? [], 'columnId'); }
}
