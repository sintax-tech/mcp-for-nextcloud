<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Access\ResourceScope\NativeTalkConversations;
use OCA\Mcp\Access\ResourceScope\TalkObjectScope;
use OCA\Mcp\Mcp\Tools\WriteTool;
use OCA\Mcp\Modules\Talk\Attachments as Attach;
use OCA\Mcp\Modules\Talk\Groups as Group;
use OCA\Mcp\Modules\Talk\Initializing as Init;
use OCA\Mcp\Modules\Talk\Joining as Join;
use OCA\Mcp\Modules\Talk\Integration as Native;
use OCA\Mcp\Modules\Talk\Locating as Locate;
use OCA\Mcp\Modules\Talk\Reading as Read;
use OCA\Mcp\Modules\Talk\TalkToolCatalog;
use OCA\Mcp\Modules\Talk\Writing as Write;
use OCA\Mcp\Tests\Architecture\Construction\Registrations;
use OCA\Mcp\Tests\Architecture\Construction\ServiceResolver;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/** Closed entrypoint inventory: adding a tool, a facade operation or a native import requires a scope decision. */
final class TalkScopeInventoryTest extends TestCase {
	/** @return void Neither list reader may silently substitute an unrestricted native source. */
	public function testRoomCandidatesAreMandatoryNonnullableConstructorPorts(): void {
		foreach ([Read\ConversationReader::class, Read\UnreadConversations::class] as $class) {
			$parameters = (new ReflectionClass($class))->getConstructor()->getParameters();
			$ports = array_values(array_filter($parameters, static fn ($parameter): bool => $parameter->getName() === 'candidates'));
			$this->assertCount(1, $ports);
			$this->assertSame(Read\RoomCandidates::class, $ports[0]->getType()->getName());
			$this->assertFalse($ports[0]->allowsNull());
			$this->assertFalse($ports[0]->isOptional());
			$this->assertFalse($ports[0]->isDefaultValueAvailable());
		}
	}
	/** Native facade => [effective scope decorator, complete nonstatic public operations]. */
	private const FACADES = [
		Locate\ConversationResolver::class => [Locate\ScopedConversationResolver::class, ['openElapsedLobby', 'resolveForReading', 'resolveForWriting']],
		Locate\UserConversationResolver::class => [Locate\ScopedUserConversationResolver::class, ['contacts', 'conversation', 'target']],
		Write\ConversationWriter::class => [Write\ScopedConversationWriter::class, ['quoteAttachment', 'quoteTarget', 'reply', 'replyMany', 'sendText']],
		Write\WritePreview::class => [Write\ScopedWritePreview::class, ['attach', 'batch', 'directMessage', 'group', 'quote', 'reply']],
		Attach\FileSharer::class => [Attach\ScopedFileSharer::class, ['attach', 'previewFile']],
		Attach\AttachmentAccess::class => [Attach\ScopedAttachmentAccess::class, ['describe', 'requireRoomShareOf']],
		Group\GroupCreator::class => [Group\ScopedGroupCreator::class, ['create']],
		Read\ConversationReader::class => [Read\ScopedConversationReader::class, ['assertReferencesAvailable', 'listConversations', 'project', 'readMessages']],
	];
	public function testEveryFacadeOperationHasAnExplicitFinalScopeDecorator(): void {
		foreach (self::FACADES as $parent => [$decorator, $expected]) {
			$methods = [];
			foreach ((new ReflectionClass($parent))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
				if (!$method->isConstructor() && !$method->isStatic()) $methods[] = $method->getName();
			}
			sort($methods); $this->assertSame($expected, $methods, $parent);
			$class = new ReflectionClass($decorator);
			$this->assertTrue($class->isFinal()); $this->assertTrue($class->isSubclassOf($parent));
			foreach ($expected as $method) $this->assertSame($decorator, $class->getMethod($method)->getDeclaringClass()->getName(), $method);
		}
	}
	public function testAllThirteenToolsAndTwentyOneEntriesUseTheEffectiveScopedComposition(): void {
		$resolver = new ServiceResolver(Registrations::capture($this), function (string $class): object {
			$this->assertFalse(str_starts_with($class, 'OCA\\Mcp\\'), 'Never double an internal gate');
			return $this->createMock($class);
		});
		$this->assertCount(13, TalkToolCatalog::TOOLS);
		$entries = 0;
		foreach (TalkToolCatalog::TOOLS as $class) {
			$this->assertInstanceOf($class, $resolver->get($class));
			$entries += is_a($class, WriteTool::class, true) ? 2 : 1;
		}
		$this->assertSame(21, $entries);
		foreach (self::FACADES as $parent => [$decorator]) $this->assertInstanceOf($decorator, $resolver->get($parent));
		$join = $resolver->get(Join\FileRoomJoinPrecondition::class);
		$this->assertInstanceOf(Join\FileRoomJoinScope::class, (new ReflectionProperty($join, 'scope'))->getValue($join));
		$this->assertInstanceOf(Init\ScopedFileRoomChecks::class, $resolver->get(Init\FileRoomChecks::class));
		$this->assertInstanceOf(Read\ScopedRoomCandidates::class, $resolver->get(Read\RoomCandidates::class));
		$admin = $resolver->get(NativeTalkConversations::class);
		$this->assertInstanceOf(Native\TalkScopeResources::class, $admin);
		$this->assertSame(Native\NativeRoomCandidates::class, (new ReflectionProperty($admin, 'native'))->getValue($admin)::class, 'Management must not inherit MCP scope');
		$this->assertInstanceOf(Native\TalkObjects::class, $resolver->get(TalkObjectScope::class));
		$shares = $resolver->get(\OCA\Mcp\Modules\Files\Sharing\RoomShareScope::class);
		$this->assertInstanceOf(Native\TalkObjects::class, (new ReflectionProperty($shares, 'talk'))->getValue($shares));
		$remover = $resolver->get(\OCA\Mcp\Modules\Files\Sharing\ShareRemover::class);
		$this->assertSame($shares, (new ReflectionProperty($remover, 'roomShares'))->getValue($remover));
		$parameters = (new ReflectionClass(\OCA\Mcp\Access\ResourceScope\NativeResourceEnumerator::class))->getConstructor()->getParameters();
		$talk = array_values(array_filter($parameters, static fn ($p): bool => $p->getType()?->getName() === NativeTalkConversations::class));
		$this->assertCount(1, $talk);
		$this->assertFalse($talk[0]->allowsNull());
		$this->assertFalse($talk[0]->isDefaultValueAvailable());
		foreach ([Read\ConversationReader::class, Read\UnreadConversations::class] as $reader) {
			$native = $reader === Read\ConversationReader::class ? (new ReflectionProperty($resolver->get($reader), 'native'))->getValue($resolver->get($reader)) : $resolver->get($reader);
			$this->assertInstanceOf(Read\ScopedRoomCandidates::class, (new ReflectionProperty($native, 'candidates'))->getValue($native));
		}
	}
	public function testEveryJoinBoundaryHasItsCompletePublicOperationInventory(): void {
		foreach ([
			Join\FileRoomJoinPrecondition::class => ['check'],
			Join\FileRoomJoinScope::class => ['require'],
			Join\FileRoomJoiner::class => ['join'],
			Native\TalkFileRoomSessions::class => ['join', 'leave', 'participates', 'participatesNow', 'room'],
		] as $class => $expected) {
			$reflection = new ReflectionClass($class);
			$this->assertTrue($reflection->isFinal());
			$methods = [];
			foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
				if (!$method->isConstructor()) $methods[] = $method->getName();
			}
			sort($methods);
			$this->assertSame($expected, $methods, $class);
		}
	}
	public function testOptionalNativeNamesOnlyExistInsideTalkIntegration(): void {
		$root = dirname(__DIR__, 4) . '/lib';
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root)) as $file) {
			if (!$file->isFile() || $file->getExtension() !== 'php') continue;
			$relative = substr($file->getPathname(), strlen($root) + 1);
			foreach (token_get_all(file_get_contents($file->getPathname())) as $token) {
				if (!is_array($token) || in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
				if (str_contains(str_replace('\\\\', '\\', $token[1]), 'OCA\\Talk\\')) $this->assertStringStartsWith('Modules/Talk/Integration/', $relative);
			}
		}
	}
}
