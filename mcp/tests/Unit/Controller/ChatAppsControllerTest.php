<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Controller;

use OCA\Mcp\Controller\ChatAppsController;
use OCA\Mcp\Mcp\Apps\ChatAppsSetting;
use OCP\IAppConfig;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** The Overview setting is a native boolean and fails closed if it cannot be read. */
final class ChatAppsControllerTest extends TestCase {
	/** An unconfigured installation uses the native default of enabled. */
	public function testDefaultsOnAndFailsClosedOnReadFailure(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueBool')->willReturnCallback(static fn (string $app, string $key, bool $default): bool => $default);
		self::assertTrue((new ChatAppsSetting($config))->enabled());

		$unavailable = $this->createMock(IAppConfig::class);
		$unavailable->method('getValueBool')->willThrowException(new RuntimeException());
		self::assertFalse((new ChatAppsSetting($unavailable))->enabled());
	}

	/** Sending a real boolean writes it and returns the persisted state. */
	public function testSavesTheSetting(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->once())->method('setValueBool')->with('mcp', ChatAppsSetting::CONFIG_KEY, false)->willReturn(true);
		$config->expects($this->once())->method('getValueBool')->with('mcp', ChatAppsSetting::CONFIG_KEY, true)->willReturn(false);
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->with('enabled')->willReturn(false);
		$response = (new ChatAppsController('mcp', $request, new ChatAppsSetting($config)))->update();
		self::assertSame(200, $response->getStatus());
		self::assertSame(['enabled' => false], $response->getData());
	}

	/** A string is invalid even if it spells a boolean value. */
	public function testRejectsANonBoolean(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->never())->method('setValueBool');
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->with('enabled')->willReturn('false');
		self::assertSame(400, (new ChatAppsController('mcp', $request, new ChatAppsSetting($config)))->update()->getStatus());
	}
}
