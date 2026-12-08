<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\ResourceScope\{MailObjectScope, NativeMailAccounts, ScopeReader};
use OCA\Mcp\Modules\Mail\Integration\{MailGateway, MailMessageGateway, MailObjectAccounts, MailScopeAccounts, MailServices, ScopedMailGateway, ScopedMailMessageGateway};
use OCA\Mcp\Modules\Mail\Locating\MailResourceScope;
use OCA\Mcp\Modules\Mail\MailRegistration;
use OCA\Mcp\Tests\Unit\Tools\Mail\FakeMailMessageApp;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** The real module registration supplies scoped tools and independent native administrative enumeration. */
final class MailScopeRegistrationTest extends TestCase {
	/** @return void no raw gateway is exposed as the container's tool-facing account or message boundary */
	public function testTheRealFactoriesBindScopedDoorsAndTheNativeAdministrativePort(): void {
		$factories = [];
		$registration = $this->createStub(IRegistrationContext::class);
		$registration->method('registerService')->willReturnCallback(static function (string $id, callable $factory) use (&$factories): void { $factories[$id] = $factory; });
		(new MailRegistration())->register($registration);
		$app = new FakeMailMessageApp();
		$scope = new MailResourceScope($this->createStub(ScopeReader::class));
		$container = new class($factories, $app, $scope, $this->createStub(GrantPolicy::class)) implements ContainerInterface {
			/** @param array<string,callable> $factories real registration factories @param MailServices $services native doubles @param MailResourceScope $scope operation policy @param GrantPolicy $policy explicit policy port */
			public function __construct(private array $factories, private MailServices $services, private MailResourceScope $scope, private GrantPolicy $policy) {}
			/** @param string $id service type @return bool whether this focused container can construct it */
			public function has(string $id): bool { return isset($this->factories[$id]) || in_array($id, [MailServices::class, MailResourceScope::class, GrantPolicy::class], true); }
			/** @param string $id service type @return object actual object constructed by the registered factory */
			public function get(string $id): object {
				return match ($id) { MailServices::class => $this->services, MailResourceScope::class => $this->scope, GrantPolicy::class => $this->policy,
					default => isset($this->factories[$id]) ? ($this->factories[$id])($this) : throw new \LogicException('Unbound service ' . $id) };
			}
		};
		self::assertInstanceOf(ScopedMailGateway::class, $container->get(MailGateway::class));
		self::assertInstanceOf(ScopedMailMessageGateway::class, $container->get(MailMessageGateway::class));
		self::assertInstanceOf(MailScopeAccounts::class, $container->get(NativeMailAccounts::class));
		self::assertInstanceOf(MailObjectAccounts::class, $container->get(MailObjectScope::class));
		self::assertSame([], $app->serviceCalls(), 'construction performs no native enumeration, sync or IMAP call');
	}
}
