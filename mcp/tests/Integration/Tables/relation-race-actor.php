<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * Renames a relation column with the real preparation, writer, receipt and native ColumnService, in a CLI request of its
 * own, while the relation gets another target between the last read of the column and the native update. The change is
 * written through a second native mapper, as another request does. Prints the receipt and the relation left in Tables.
 */

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Tables\Integration\{SchemaNativeWriter, SchemaObservation, SchemaPreparation, SchemaServices, TablesWriteCapabilities, UpdateColumnAction};
use OCA\Mcp\Tests\Integration\Tables\Write\WriteCellScene;
use OCP\App\IAppManager;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;

require dirname(__DIR__) . '/bootstrap.php';
[, $uid] = $argv;
$in = json_decode((string)stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
if (!in_array($uid, WriteCellScene::USERS, true)) {
	throw new RuntimeException('Not a user of the disposable Tables scene');
}
Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($uid));
Server::get(IAppManager::class)->loadApp('tables');

$services = Server::get(SchemaServices::class);
$mapper = $services->get('columnMapper', $uid);
$column = $mapper->find($in['column_id']);
// As an older Tables stored it: other spacing, the author not at the end, and any author when the proof names one.
$author = array_key_exists('author', $in) ? ['targetSetBy' => $in['author']] : [];
$legacy = json_encode($author + array_reverse($column->getCustomSettingsArray()), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
$column->setCustomSettings($legacy);
$mapper->update($column);
$racing = new class($services, $in['column_id'], $in['settings'] ?? null) extends SchemaServices {
	/** @var int How many times the target was changed. */
	public int $changes = 0;

	/** @param SchemaServices $inner Real services. @param int $column Relation column. @param array<string,mixed>|null $settings Its new target and label, null to change nothing. */
	public function __construct(private SchemaServices $inner, private int $column, private ?array $settings) {
	}

	/** @return string Installed Tables version. */
	public function version(): string {
		return $this->inner->version();
	}

	/** @param string $name Native service. @param string $uid Caller. @return object The real one; the target changes right before ColumnService is handed over. */
	public function get(string $name, string $uid): object {
		if ($name === 'columns' && $this->settings !== null) {
			$this->changes++;
			$mapper = $this->inner->get('columnMapper', $uid);
			$column = $mapper->find($this->column);
			$column->setCustomSettings(json_encode($this->settings + $column->getCustomSettingsArray(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
			$mapper->update($column);
		}
		return $this->inner->get($name, $uid);
	}
};
$action = new UpdateColumnAction(Server::get(SchemaPreparation::class), new SchemaNativeWriter($racing), Server::get(SchemaObservation::class));
$observed = Server::get(GrantPolicy::class)->within($uid, static function () use ($action, $in, $uid): array {
	$args = ['table_id' => $in['table_id'], 'column_id' => $in['column_id'], 'patch' => ['title' => $in['title']]];
	$prepared = $action->prepare($args, $uid, (string)Server::get(TablesWriteCapabilities::class)->profile());
	return $action->observe($prepared, $action->apply($prepared, $uid), $uid);
});
$stored = $services->get('columnMapper', $uid)->find($in['column_id'])->getCustomSettings();
echo json_encode(['kept' => $stored === $legacy, 'text' => $stored, 'changes' => $racing->changes, 'observed' => $observed], JSON_THROW_ON_ERROR);
