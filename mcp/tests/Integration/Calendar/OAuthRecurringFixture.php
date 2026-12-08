<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Calendar;

use Closure;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\IUser;
use OCP\Server;
use PHPUnit\Framework\Assert;
use Throwable;

/** HTTP/PKCE session and native DAV scene for one disposable OAuthAccountTestCase account. */
final class OAuthRecurringFixture {
	/** @param IUser $user Account created and deleted by OAuthAccountTestCase. @param string $verifier In-memory PKCE verifier. @param string $challenge Its S256 challenge. */
	public function __construct(private IUser $user, private string $verifier, private string $challenge) {
	}

	/** @param Closure(RecurringCalendarScene,OAuthWriteLifecycle):void $action Native observations around the caller's OAuth operations. @return void Preserve primary errors while closing the independent scene and OAuth connection. */
	public function run(Closure $action): void {
		$uid = $this->user->getUID();
		Assert::assertMatchesRegularExpression('/^mcp-it-gen-[a-f0-9]{12}$/D', $uid);
		Assert::assertTrue(Server::get(IAppManager::class)->isEnabledForUser('calendar', $this->user), 'Native Calendar app required');
		$this->user->setSystemEMailAddress($uid . '@example.invalid');
		foreach (['lang' => 'en', 'timezone' => 'UTC'] as $key => $value) { Server::get(IConfig::class)->setUserValue($uid, 'core', $key, $value); }
		$session = new OAuthConsentSession($this->user, $this->verifier, $this->challenge);
		$scene = new RecurringCalendarScene();
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$scene->openForOAuthActor($uid, $client);
			foreach (['read', 'create', 'edit', 'recurrence'] as $operation) { Server::get(GrantPolicy::class)->setGrant($uid, 'calendar', $operation, true); }
			$action($scene, new OAuthWriteLifecycle($uid, $client));
		} catch (Throwable $error) { $failure = $error; throw $error; }
		finally {
			$primary = $failure;
			try { $scene->close(); }
			catch (Throwable $cleanup) {
				$failure ??= $cleanup;
				@file_put_contents('/tmp/mcp-it-observations.txt', sprintf("[Q3 recurrence cleanup] class=%s code=%s\n", $cleanup::class, (string)$cleanup->getCode()), FILE_APPEND);
			}
			$session->close($failure);
			if ($primary === null && $failure !== null) { throw $failure; }
		}
	}
}
