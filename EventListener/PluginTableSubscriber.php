<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Mautic\PluginBundle\Event\PluginInstallEvent;
use Mautic\PluginBundle\Event\PluginUpdateEvent;
use Mautic\PluginBundle\PluginEvents;
use MauticPlugin\RgeStudioConnectorBundle\Entity\DesignLink;
use MauticPlugin\RgeStudioConnectorBundle\Entity\EmailRuleValues;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRule;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class PluginTableSubscriber implements EventSubscriberInterface
{
    public const BUNDLE = 'RgeStudioConnectorBundle';

    public const ENTITIES = [DesignLink::class, TagRule::class, EmailRuleValues::class];

    /**
     * Build the subscriber.
     *
     * @param EntityManagerInterface $entityManager Entity manager whose connection creates the tables
     */
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * Listen to plugin installs and updates after Mautic's own schema step.
     *
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            PluginEvents::ON_PLUGIN_INSTALL => ['createMissingTables', -10],
            PluginEvents::ON_PLUGIN_UPDATE  => ['createMissingTables', -10],
        ];
    }

    /**
     * Create every table of this plugin that does not exist yet.
     *
     * Mautic creates a plugin's tables only on its first install, and none when one of them already exists. So a
     * table added in a later version is created here when the plugins are reloaded with the higher version.
     *
     * @param PluginInstallEvent|PluginUpdateEvent $event Plugin install or update
     *
     * @return void
     */
    public function createMissingTables(PluginInstallEvent|PluginUpdateEvent $event): void
    {
        if (self::BUNDLE !== $event->getPlugin()->getBundle()) {
            return;
        }

        $connection    = $this->entityManager->getConnection();
        $schemaManager = $connection->createSchemaManager();
        $missingTables = [];
        foreach (self::ENTITIES as $class) {
            $metadata = $this->entityManager->getClassMetadata($class);
            if (!$schemaManager->tablesExist([$metadata->getTableName()])) {
                $missingTables[] = $metadata;
            }
        }

        foreach ((new SchemaTool($this->entityManager))->getCreateSchemaSql($missingTables) as $statement) {
            $connection->executeStatement($statement);
        }
    }
}
