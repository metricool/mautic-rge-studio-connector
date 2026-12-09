<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Unit\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\PluginBundle\Entity\Plugin;
use Mautic\PluginBundle\Event\PluginInstallEvent;
use Mautic\PluginBundle\Event\PluginUpdateEvent;
use Mautic\PluginBundle\PluginEvents;
use MauticPlugin\RgeStudioConnectorBundle\EventListener\PluginTableSubscriber;
use PHPUnit\Framework\TestCase;

final class PluginTableSubscriberTest extends TestCase
{
    /**
     * Plugin installs and updates are both handled, after Mautic's own schema step.
     *
     * @return void
     */
    public function testListensToInstallsAndUpdatesAfterMautic(): void
    {
        self::assertSame([
            PluginEvents::ON_PLUGIN_INSTALL => ['createMissingTables', -10],
            PluginEvents::ON_PLUGIN_UPDATE  => ['createMissingTables', -10],
        ], PluginTableSubscriber::getSubscribedEvents());
    }

    /**
     * Every entity of the plugin is in the list of tables to create.
     *
     * @return void
     */
    public function testEveryEntityIsListed(): void
    {
        $files = glob(__DIR__.'/../../../Entity/*.php') ?: [];
        $names = array_map(static fn (string $file): string => 'MauticPlugin\\RgeStudioConnectorBundle\\Entity\\'.basename($file, '.php'), $files);
        sort($names);
        $listedEntities = PluginTableSubscriber::ENTITIES;
        sort($listedEntities);

        self::assertSame($names, $listedEntities);
    }

    /**
     * Another plugin's install or update touches nothing.
     *
     * @return void
     */
    public function testOtherPluginsAreIgnored(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('getConnection');
        $entityManager->expects(self::never())->method('getClassMetadata');
        $subscriber = new PluginTableSubscriber($entityManager);

        $plugin = new Plugin();
        $plugin->setBundle('MauticFocusBundle');
        $subscriber->createMissingTables(self::installEvent($plugin));
        $subscriber->createMissingTables(self::updateEvent($plugin));
    }

    /**
     * Install event. Mautic 7.2 takes the metadata and schema arguments, Mautic 5.2 ignores them.
     *
     * @param Plugin $plugin Plugin being installed
     *
     * @return PluginInstallEvent
     */
    public static function installEvent(Plugin $plugin): PluginInstallEvent
    {
        return new PluginInstallEvent($plugin, null, null);
    }

    /**
     * Update event. Mautic 7.2 takes the metadata and schema arguments, Mautic 5.2 ignores them.
     *
     * @param Plugin $plugin Plugin being updated
     *
     * @return PluginUpdateEvent
     */
    public static function updateEvent(Plugin $plugin): PluginUpdateEvent
    {
        return new PluginUpdateEvent($plugin, '1.0.0', null, null);
    }
}
