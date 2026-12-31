<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Notes;

use OCA\Mcp\Mcp\Tools\WriteTool;
use OCA\Mcp\Modules\Notes\Locating\NotesRepository;
use OCA\Mcp\Modules\Notes\Locating\ScopedNotesRepository;
use OCA\Mcp\Modules\Notes\NotesToolCatalog;
use OCA\Mcp\Modules\Notes\Reading\NoteResourceReader;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;

/** Prevents a new Notes entry or inherited native repository method silently bypassing scope. */
final class NoteScopeInventoryTest extends TestCase {
	/** @return void Every instance API of the repository must be declared by its decorator. */
	public function testEveryRepositoryInstanceEntryIsOverridden(): void {
		$decorator = new ReflectionClass(ScopedNotesRepository::class);
		$base = new ReflectionClass(NotesRepository::class);
		$checked = [];
		foreach ($base->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
			if ($method->isStatic()) { continue; }
			self::assertSame(ScopedNotesRepository::class, $decorator->getMethod($method->getName())->getDeclaringClass()->getName());
			$checked[] = $method->getName();
		}
		self::assertContains('all', $checked);
		self::assertContains('find', $checked);
		self::assertContains('category', $checked);
		self::assertContains('existingAncestor', $checked);
	}

	/** @return void Three reads, four preview/execute pairs and the resource remain explicitly inventoried. */
	public function testPublishedEntriesHaveAnExplicitInventory(): void {
		$expected = ['ListNotes::execute', 'SearchNotes::execute', 'ReadNote::execute',
			'CreateNote::execute', 'CreateNote::preview', 'EditNote::execute', 'EditNote::preview',
			'MoveNote::execute', 'MoveNote::preview', 'DeleteNote::execute', 'DeleteNote::preview',
			'NoteResourceReader::read', 'NoteResourceReader::assertReadable'];
		$found = [];
		foreach (NotesToolCatalog::TOOLS as $class) {
			$reflection = new ReflectionClass($class);
			$found[] = $reflection->getShortName() . '::execute';
			if ($reflection->implementsInterface(WriteTool::class)) { $found[] = $reflection->getShortName() . '::preview'; }
		}
		foreach ((new ReflectionClass(NoteResourceReader::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
			if (!$method->isConstructor()) { $found[] = 'NoteResourceReader::' . $method->getName(); }
		}
		self::assertSame($expected, $found);
	}

	/** @return void Both imports and fully qualified Notes native names belong exclusively to Integration. */
	public function testNativeNotesNamesStayInsideIntegration(): void {
		$root = dirname((new ReflectionClass(NotesRepository::class))->getFileName(), 2);
		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
			if (!$file->isFile() || $file->getExtension() !== 'php' || str_contains($file->getPathname(), '/Integration/')) { continue; }
			$source = file_get_contents($file->getPathname());
			self::assertDoesNotMatchRegularExpression('/(?:use\s+|\\\\)OCA\\\\Notes\\\\/', $source, $file->getPathname());
		}
	}
}
