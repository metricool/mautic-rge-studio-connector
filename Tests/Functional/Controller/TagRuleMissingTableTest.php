<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\PluginBundle\Entity\Plugin;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRule;
use MauticPlugin\RgeStudioConnectorBundle\EventListener\PluginTableSubscriber;
use MauticPlugin\RgeStudioConnectorBundle\Tests\Unit\EventListener\PluginTableSubscriberTest as EventFactory;
use Symfony\Component\HttpFoundation\Response;

final class TagRuleMissingTableTest extends MauticMysqlTestCase
{
    protected $useCleanupRollback = false;

    /**
     * Create the dropped table again, because Mautic's database reset only empties tables.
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
     * Before the plugins are reloaded the page still opens, empty, and says what to do.
     *
     * @return void
     */
    public function testMissingTableIsExplained(): void
    {
        $this->em->getConnection()->executeStatement('DROP TABLE '.$this->em->getClassMetadata(TagRule::class)->getTableName());

        $crawler = $this->client->request('GET', '/s/rge-studio/tag-rules');

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('The tag rule tables are missing. Mautic creates them when the plugins are reloaded after the plugin is installed or updated.', (string) $this->client->getResponse()->getContent());
        self::assertCount(1, $crawler->filter('#rge-tag-rules-empty'));
    }
}
