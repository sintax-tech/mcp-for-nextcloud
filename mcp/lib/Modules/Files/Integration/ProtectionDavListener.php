<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Integration;

use OCA\DAV\Events\SabrePluginAddEvent;
use OCA\Mcp\Access\ResourceScope\EffectiveProtection;
use OCP\App\IAppManager;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;

/**
 * Adds {@see ProtectionDavPlugin} to every DAV server that dispatches the typed `SabrePluginAddEvent`, the extension
 * point apps/dav/lib/Server.php gives other apps (266-268 of v34.0.4, 268-270 of v35.0.1).
 *
 * Adding the plugin costs nothing per request: the protection and its policy reads are resolved from the container
 * only when a PROPFIND asks for the property.
 *
 * @template-implements IEventListener<Event>
 */
final class ProtectionDavListener implements IEventListener {
	/**
	 * @param IUserSession $session the signed-in user of the DAV request
	 * @param IAppManager $apps whether this app is enabled for that user
	 * @param ContainerInterface $container the app container, asked for the protection only when it is needed
	 */
	public function __construct(
		private IUserSession $session,
		private IAppManager $apps,
		private ContainerInterface $container,
	) {
	}

	/**
	 * Registers this listener; the native event class is named only here, in the Integration of Files.
	 *
	 * @param IRegistrationContext $context registration context of the app
	 * @return void
	 */
	public static function register(IRegistrationContext $context): void {
		$context->registerEventListener(SabrePluginAddEvent::class, self::class);
	}

	/**
	 * @param Event $event the typed plugin event of a DAV server
	 * @return void
	 */
	public function handle(Event $event): void {
		if (!$event instanceof SabrePluginAddEvent) {
			return;
		}
		$container = $this->container;
		$event->getServer()->addPlugin(new ProtectionDavPlugin(
			$this->session,
			$this->apps,
			static fn (): EffectiveProtection => $container->get(EffectiveProtection::class),
		));
	}
}
