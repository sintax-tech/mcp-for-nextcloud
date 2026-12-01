<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Modules\Calendar\Integration\AvailabilityPropertyAccess;
use PHPUnit\Framework\TestCase;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\PropFind;
use Sabre\DAV\Server;
use Sabre\DAVACL\Plugin;

/** A native read denial must abort before DAVACL can hide the availability property. */
final class AvailabilityPropertyAccessTest extends TestCase {
	/** @return void only availability is guarded; all privilege evaluation is delegated to native ACL */
	public function testDenialPrecedesNativePropertyHiding(): void {
		$server = new Server();
		$acl = $this->createMock(Plugin::class);
		$acl->method('getPluginName')->willReturn('acl');
		$acl->expects(self::once())->method('checkPrivileges')->with('calendars/bob/inbox', '{DAV:}read')->willThrowException(new Forbidden());
		$server->addPlugin($acl);
		(new AvailabilityPropertyAccess())->install($server);
		$hidden = false;
		$server->on('propFind', static function () use (&$hidden): void { $hidden = true; }, 20);
		try {
			$find = new PropFind('calendars/bob/inbox', [AvailabilityPropertyAccess::PROPERTY]);
			$server->emit('propFind', [$find, new \Sabre\DAV\SimpleCollection('inbox')]);
			self::fail('Denied availability must not be hidden as missing');
		} catch (Forbidden) {
			self::assertFalse($hidden);
		}
	}

	/** @return void a legitimate missing property and unrelated properties remain untouched */
	public function testReadAllowedDoesNotInventOrReadProperties(): void {
		$server = new Server();
		$acl = $this->createMock(Plugin::class);
		$acl->method('getPluginName')->willReturn('acl');
		$acl->expects(self::once())->method('checkPrivileges')->with('calendars/bob/inbox', '{DAV:}read')->willReturn(true);
		$server->addPlugin($acl);
		(new AvailabilityPropertyAccess())->install($server);
		$missing = new PropFind('calendars/bob/inbox', [AvailabilityPropertyAccess::PROPERTY]);
		$server->emit('propFind', [$missing, new \Sabre\DAV\SimpleCollection('inbox')]);
		self::assertSame(404, $missing->getStatus(AvailabilityPropertyAccess::PROPERTY));
		$unrelated = new PropFind('calendars/bob/inbox', ['{DAV:}displayname']);
		$server->emit('propFind', [$unrelated, new \Sabre\DAV\SimpleCollection('inbox')]);
		self::assertSame(404, $unrelated->getStatus('{DAV:}displayname'));
	}
}
