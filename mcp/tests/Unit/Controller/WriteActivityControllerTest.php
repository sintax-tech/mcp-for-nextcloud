<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Controller;

use OCA\Mcp\Controller\WriteActivityController;
use OCA\Mcp\Mcp\Activity\WriteActivitySetting;
use OCP\IAppConfig;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;

/** The switch of MCP writes in Activity is a native boolean, off by default. */
final class WriteActivityControllerTest extends TestCase {
	/** An unconfigured installation publishes nothing. */
	public function testDefaultsOff(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueBool')->willReturnCallback(static fn (string $app, string $key, bool $default): bool => $default);
		self::assertFalse((new WriteActivitySetting($config))->enabled());
	}

	/** Sending a real boolean writes it and returns the persisted state. */
	public function testSavesTheSetting(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->once())->method('setValueBool')->with('mcp', WriteActivitySetting::CONFIG_KEY, true)->willReturn(true);
		$config->expects($this->once())->method('getValueBool')->with('mcp', WriteActivitySetting::CONFIG_KEY, false)->willReturn(true);
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->with('enabled')->willReturn(true);
		$response = (new WriteActivityController('mcp', $request, new WriteActivitySetting($config)))->update();
		self::assertSame(200, $response->getStatus());
		self::assertSame(['enabled' => true], $response->getData());
	}

	/** A string is invalid even if it spells a boolean value. */
	public function testRejectsANonBoolean(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->never())->method('setValueBool');
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->with('enabled')->willReturn('false');
		self::assertSame(400, (new WriteActivityController('mcp', $request, new WriteActivitySetting($config)))->update()->getStatus());
	}
}
