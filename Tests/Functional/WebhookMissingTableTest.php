<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Email;
use Mautic\PluginBundle\Entity\Plugin;
use MauticPlugin\RgeStudioConnectorBundle\Entity\DesignLink;
use MauticPlugin\RgeStudioConnectorBundle\EventListener\PluginTableSubscriber;
use MauticPlugin\RgeStudioConnectorBundle\Tests\Unit\EventListener\PluginTableSubscriberTest as EventFactory;
use Symfony\Component\HttpFoundation\Response;

final class WebhookMissingTableTest extends MauticMysqlTestCase
{
    private const SECRET = 'test-secret-value';

    protected $useCleanupRollback = false;

    /**
     * Boot Mautic with the connector set to the fixture admin user and a known secret.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->configParams['rge_studio_connector_secret']  = self::SECRET;
        $this->configParams['rge_studio_connector_user_id'] = 1;
        parent::setUp();
    }

    /**
     * Create the dropped tables again, because Mautic's database reset only empties tables.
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
     * An export that arrives before the plugins are reloaded made the design link table gets 503, as the connection
     * test does, so RGE Studio can send it again later, and creates no email.
     *
     * @return void
     */
    public function testExportBeforeTheDesignLinkTableExistsAnswers503(): void
    {
        $this->em->getConnection()->executeStatement('DROP TABLE '.$this->em->getClassMetadata(DesignLink::class)->getTableName());

        $this->client->request('POST', '/rge-studio/webhook', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_SECRET' => self::SECRET], (string) json_encode([
            'name'          => 'Spring offer',
            'html'          => '<!DOCTYPE html><html lang="en"><body><p><a href="{unsubscribe_url}">{unsubscribe_url}</a></p></body></html>',
            'template_type' => 'email',
            'subject'       => 'Our spring offer',
            'status'        => 'in_review',
            'edit_url'      => 'https://reallygoodemails.com/app/1/2/3/1234567/edit/message',
            'tags'          => ['pr'],
        ]));

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $this->client->getResponse()->getStatusCode());
        self::assertSame(['error' => 'The connector is not configured.'], json_decode((string) $this->client->getResponse()->getContent(), true));
        self::assertSame(0, $this->em->getRepository(Email::class)->count([]));
    }
}
