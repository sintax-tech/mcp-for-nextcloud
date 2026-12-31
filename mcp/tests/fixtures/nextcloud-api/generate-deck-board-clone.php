<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Usage: php generate-deck-board-clone.php <official Deck 1.19.4 archive>
$sha = '89f8638a39f2077b56910a85fb6782a7127d58028385cb3c5239d9ceb60f6769';
$archive = $argv[1] ?? '';
if (!is_file($archive) || hash_file('sha256', $archive) !== $sha) {
	throw new InvalidArgumentException('Expected the pinned Deck 1.19.4 archive.');
}
$members = [
	'Service/BoardService.php' => ['clone', 'cloneCards', 'addAcl'],
	'Service/PermissionService.php' => ['canCreate', 'checkPermission'],
	'Service/AssignmentService.php' => ['assignUser'],
	'Notification/NotificationHelper.php' => ['sendBoardShared', 'sendCardAssigned'],
	'Db/BoardMapper.php' => ['findAllByOwner'],
	'Db/StackMapper.php' => ['findAll'],
	'Db/CardMapper.php' => ['findAllForStacks', 'findAllArchivedForStacks'],
	'Db/LabelMapper.php' => ['findAssignedLabelsForCard'],
	'Db/AssignmentMapper.php' => ['findAll'],
];
$files = [];
foreach ($members as $file => $methods) {
	$path = 'lib/' . $file;
	$process = proc_open(['tar', '-xOzf', $archive, 'deck/' . $path], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
	if (!is_resource($process)) {
		throw new RuntimeException('Cannot read the pinned Deck source.');
	}
	$source = stream_get_contents($pipes[1]);
	fclose($pipes[1]);
	if (proc_close($process) !== 0 || !$source) {
		throw new RuntimeException('Missing source in the pinned Deck archive.');
	}
	$signatures = [];
	foreach ($methods as $method) {
		if (!preg_match('/^[\t ]*(?:public|private) function ' . $method . '\([^)]*\)[^{]*\{/m', $source, $matches)) {
			throw new RuntimeException('Missing native method ' . $method);
		}
		$signatures[$method] = preg_replace('/\s+/', ' ', trim(substr($matches[0], 0, -1)));
	}
	$files[$path] = ['sha256' => hash('sha256', $source), 'signatures' => $signatures];
}
$data = ['deck' => '1.19.4', 'url' => 'https://github.com/nextcloud/deck/releases/download/v1.19.4/deck-v1.19.4.tar.gz',
	'sha256' => $sha, 'files' => $files];
file_put_contents(__DIR__ . '/deck-board-clone-sources.json', json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
