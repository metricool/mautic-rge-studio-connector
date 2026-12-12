<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Functional\EventListener;

use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\ORM\Tools\ToolEvents;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\PluginBundle\Entity\Plugin;
use MauticPlugin\RgeStudioConnectorBundle\Entity\EmailRuleValues;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRule;
use MauticPlugin\RgeStudioConnectorBundle\EventListener\PluginTableSubscriber;
use MauticPlugin\RgeStudioConnectorBundle\Tests\Unit\EventListener\PluginTableSubscriberTest as EventFactory;

final class PluginTableSubscriberTest extends MauticMysqlTestCase
{
    protected $useCleanupRollback = false;

    /**
     * Create any table a failed test left dropped, because Mautic's database reset only empties tables.
     *
     * @return void
     */
    protected function beforeTearDown(): void
    {
        $plugin = new Plugin();
        $plugin->setBundle(PluginTableSubscriber::BUNDLE);
        (new PluginTableSubscriber($this->em))->createMissingTables(EventFactory::installEvent($plugin));
    }

    /**
     * An update of the plugin creates the tables added since its install, exactly as a fresh install would.
     *
     * @return void
     */
    public function testUpdateCreatesTheMissingTables(): void
    {
        $this->dropTable(TagRule::class);
        $this->dropTable(EmailRuleValues::class);
        $schemaManager = $this->em->getConnection()->createSchemaManager();
        self::assertFalse($schemaManager->tablesExist([$this->table(TagRule::class)]));

        $plugin = new Plugin();
        $plugin->setBundle(PluginTableSubscriber::BUNDLE);
        (new PluginTableSubscriber($this->em))->createMissingTables(EventFactory::updateEvent($plugin));

        self::assertTrue($schemaManager->tablesExist([$this->table(TagRule::class), $this->table(EmailRuleValues::class)]));
        $metadata = [$this->em->getClassMetadata(TagRule::class), $this->em->getClassMetadata(EmailRuleValues::class)];
        $update   = (new SchemaTool($this->em))->getUpdateSchemaSql($metadata);
        self::assertSame([], array_values(array_filter($update, fn (string $sql): bool => str_contains($sql, $this->table(TagRule::class)) || str_contains($sql, $this->table(EmailRuleValues::class)))));
    }

    /**
     * Tables that already exist are left as they are, rows included.
     *
     * @return void
     */
    public function testExistingTablesAreKept(): void
    {
        $table = $this->table(TagRule::class);
        $this->em->getConnection()->insert($table, ['tag' => 'pr', 'lang' => '', 'from_name' => 'Press']);

        $plugin = new Plugin();
        $plugin->setBundle(PluginTableSubscriber::BUNDLE);
        (new PluginTableSubscriber($this->em))->createMissingTables(EventFactory::updateEvent($plugin));

        self::assertSame('Press', $this->em->getConnection()->fetchOne('SELECT from_name FROM '.$table." WHERE tag = 'pr'"));
    }

    /**
     * An install after the plugin row was deleted creates a table that is missing while another one still exists.
     *
     * @return void
     */
    public function testInstallCreatesATableMissingNextToAnother(): void
    {
        $this->dropTable(EmailRuleValues::class);

        $plugin = new Plugin();
        $plugin->setBundle(PluginTableSubscriber::BUNDLE);
        (new PluginTableSubscriber($this->em))->createMissingTables(EventFactory::installEvent($plugin));

        self::assertTrue($this->em->getConnection()->createSchemaManager()->tablesExist([$this->table(EmailRuleValues::class)]));
    }

    /**
     * A table another schema listener adds, such as Messenger's, is not created again when it exists, whether one of the
     * plugin's tables is missing or none is, as Mautic 7.3 does for its own install.
     *
     * @return void
     */
    public function testTableAddedByAnotherListenerIsLeftAlone(): void
    {
        $connection = $this->em->getConnection();
        $otherTable = 'test_rge_other_listener_table';
        $connection->executeStatement('CREATE TABLE IF NOT EXISTS '.$otherTable.' (id INT NOT NULL, PRIMARY KEY (id))');
        $listener = new class($otherTable) {
            /**
             * Build the listener.
             *
             * @param string $tableName Table it adds to every generated schema
             */
            public function __construct(private string $tableName)
            {
            }

            /**
             * Add the table to the generated schema, as Messenger's Doctrine transport does.
             *
             * @param GenerateSchemaEventArgs $args Schema event
             *
             * @return void
             */
            public function postGenerateSchema(GenerateSchemaEventArgs $args): void
            {
                $args->getSchema()->createTable($this->tableName)->addColumn('id', 'integer');
            }
        };
        $this->em->getEventManager()->addEventListener(ToolEvents::postGenerateSchema, $listener);

        try {
            $plugin = new Plugin();
            $plugin->setBundle(PluginTableSubscriber::BUNDLE);
            $subscriber = new PluginTableSubscriber($this->em);
            $subscriber->createMissingTables(EventFactory::updateEvent($plugin));

            $this->dropTable(TagRule::class);
            $subscriber->createMissingTables(EventFactory::updateEvent($plugin));

            self::assertTrue($connection->createSchemaManager()->tablesExist([$this->table(TagRule::class), $otherTable]));
        } finally {
            $this->em->getEventManager()->removeEventListener(ToolEvents::postGenerateSchema, $listener);
            $connection->executeStatement('DROP TABLE IF EXISTS '.$otherTable);
        }
    }

    /**
     * Drop the table of an entity.
     *
     * @param class-string $entity Entity class
     *
     * @return void
     */
    private function dropTable(string $entity): void
    {
        $this->em->getConnection()->executeStatement('DROP TABLE IF EXISTS '.$this->table($entity));
    }

    /**
     * Table name of an entity with the test prefix.
     *
     * @param class-string $entity Entity class
     *
     * @return string
     */
    private function table(string $entity): string
    {
        return $this->em->getClassMetadata($entity)->getTableName();
    }
}
