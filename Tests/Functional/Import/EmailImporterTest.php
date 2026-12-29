<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Functional\Import;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CategoryBundle\Entity\Category;
use Mautic\CoreBundle\Helper\PathsHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Model\EmailModel;
use Mautic\FormBundle\Entity\Action;
use Mautic\FormBundle\Entity\Form;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Model\ListModel;
use Mautic\ProjectBundle\Entity\Project;
use Mautic\ProjectBundle\Model\ProjectModel;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Model\UserModel;
use Mautic\UserBundle\Security\DummyToken;
use MauticPlugin\RgeStudioConnectorBundle\Entity\DesignLink;
use MauticPlugin\RgeStudioConnectorBundle\Entity\EmailRuleSegment;
use MauticPlugin\RgeStudioConnectorBundle\Entity\EmailRuleValues;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRule;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRuleSegment;
use MauticPlugin\RgeStudioConnectorBundle\Import\ActAsUser;
use MauticPlugin\RgeStudioConnectorBundle\Import\Claim;
use MauticPlugin\RgeStudioConnectorBundle\Import\ConnectorConfigurationException;
use MauticPlugin\RgeStudioConnectorBundle\Import\DesignLanguageReader;
use MauticPlugin\RgeStudioConnectorBundle\Import\DesignLinkStore;
use MauticPlugin\RgeStudioConnectorBundle\Import\EmailImporter;
use MauticPlugin\RgeStudioConnectorBundle\Import\EmailUsage;
use MauticPlugin\RgeStudioConnectorBundle\Import\ImageFiles;
use MauticPlugin\RgeStudioConnectorBundle\Import\ImageImporter;
use MauticPlugin\RgeStudioConnectorBundle\Import\ImageImportResult;
use MauticPlugin\RgeStudioConnectorBundle\Import\ImportBusyException;
use MauticPlugin\RgeStudioConnectorBundle\Import\ImportProject;
use MauticPlugin\RgeStudioConnectorBundle\Import\ImportResult;
use MauticPlugin\RgeStudioConnectorBundle\Import\LinkChecker;
use MauticPlugin\RgeStudioConnectorBundle\Import\MauticImportProject;
use MauticPlugin\RgeStudioConnectorBundle\Import\NoImportProject;
use MauticPlugin\RgeStudioConnectorBundle\Import\SendingWithoutLinkWriter;
use MauticPlugin\RgeStudioConnectorBundle\Import\UnsubscribeLinkChecker;
use MauticPlugin\RgeStudioConnectorBundle\Payload\DesignExport;
use MauticPlugin\RgeStudioConnectorBundle\Payload\DesignExportParser;
use MauticPlugin\RgeStudioConnectorBundle\Settings\ConnectorSettings;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\EmailSettingsFiller;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\RuleValues;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\RuleValuesWriter;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\TagRuleMatcher;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\TagRuleStore;
use MauticPlugin\RgeStudioConnectorBundle\Tests\Unit\SettingsStub;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class EmailImporterTest extends MauticMysqlTestCase
{
    private const PNG     = "\x89PNG\r\n\x1a\n\x00\x00\x00\x0DIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89";
    private const WORKING = '<p><a href="{unsubscribe_url}">Unsubscribe</a></p>';

    private const SET_BY_TAG = ['allowSendingWithoutUnsubscribeLink' => true, 'allowSendingWithoutUnsubscribeLinkSetByTag' => true];

    /**
     * Every problem is flagged in the name and listed in the description under its marker.
     *
     * @return void
     */
    public function testNameAndDescriptionListEveryProblem(): void
    {
        $result = $this->importer()->import($this->export([
            'html'    => '<p>No link</p><img src="https://cdn.example.org/missing.png">',
            'subject' => '',
            'title'   => '',
            'tags'    => ['mautic-campaign', 'mautic-segment'],
        ]), microtime(true));

        $email = $this->email($result);
        self::assertSame(ImportResult::CREATED, $result->state);
        self::assertSame('list', $email->getEmailType());
        self::assertSame(4, $result->problems);
        self::assertSame('[FIX UNSUBSCRIBE] [FIX IMAGES] [FIX EMAIL] Spring offer', $email->getName());
        self::assertNull($email->getSubject());
        self::assertSame(implode("\n", [
            '[FIX UNSUBSCRIBE] There is no working unsubscribe link. Use {unsubscribe_url} as the whole link address, or {unsubscribe_text} as text.',
            '[FIX IMAGES] https://cdn.example.org/missing.png: The image server answered 404.',
            '[FIX EMAIL] The design has both type tags (mautic-campaign and mautic-segment), so it was saved as a segment email.',
            '[FIX EMAIL] The design has no subject.',
        ]), $email->getDescription());
    }

    /**
     * An export saved with an image not copied is applied again when sent again, so its images are tried again,
     * while an export with every image copied changes nothing when sent again.
     *
     * @return void
     */
    public function testExportWithImagesNotCopiedIsAppliedAgainWhenSentAgain(): void
    {
        $missing = $this->export(['html' => self::WORKING.'<img src="https://cdn.example.org/missing.png">']);
        $first   = $this->importer()->import($missing, microtime(true));
        $again   = $this->importer()->import($missing, microtime(true));

        self::assertSame(ImportResult::CREATED, $first->state);
        self::assertSame(ImportResult::UPDATED, $again->state);
        self::assertSame($first->emailId, $again->emailId);

        $copied = $this->export(['html' => self::WORKING.'<img src="https://cdn.example.org/a.png">']);
        $this->importer()->import($copied, microtime(true));
        $same = $this->importer()->import($copied, microtime(true));

        self::assertSame(ImportResult::UNCHANGED, $same->state);
        self::assertSame($first->emailId, $same->emailId);
    }

    /**
     * An email that Mautic considers locked, because another user has it open in the editor, is left alone: the
     * export becomes a new flagged copy, and the next export updates that copy.
     *
     * @return void
     */
    public function testEmailOpenInMauticGetsANewCopy(): void
    {
        $first = $this->importer()->import($this->export(), microtime(true));
        $sales = $this->em->getRepository(User::class)->findOneBy(['username' => 'sales']);
        self::assertInstanceOf(User::class, $sales);
        $open = $this->email($first);
        $open->setCheckedOut(new \DateTime());
        $open->setCheckedOutBy($sales);
        $this->em->persist($open);
        $this->em->flush();
        $this->em->clear();

        $copy = $this->importer()->import($this->export(['subject' => 'New subject']), microtime(true));

        self::assertSame(ImportResult::CREATED, $copy->state);
        self::assertNotSame($first->emailId, $copy->emailId);
        self::assertSame('Our spring offer', $this->email($first)->getSubject());
        self::assertSame('[FIX EMAIL] Spring offer', $this->email($copy)->getName());
        self::assertStringContainsString('[FIX EMAIL] Email '.$first->emailId.' was open in Mautic, so this is a new copy.', (string) $this->email($copy)->getDescription());

        $next = $this->importer()->import($this->export(['subject' => 'Third subject']), microtime(true));

        self::assertSame(ImportResult::UPDATED, $next->state);
        self::assertSame($copy->emailId, $next->emailId);
        self::assertSame('Spring offer', $this->email($next)->getName());
    }

    /**
     * An import that fails while saving rolls its transaction back, frees the design for the next export and passes
     * the failure on.
     *
     * @return void
     */
    public function testFailedImportRollsBackAndFreesTheDesign(): void
    {
        $failing = new class() implements ImportProject {
            /**
             * Check nothing.
             *
             * @return void
             */
            public function check(): void
            {
            }

            /**
             * No project to prepare.
             *
             * @param User $user Import user
             *
             * @return int
             */
            public function prepare(User $user): int
            {
                return 0;
            }

            /**
             * Fail while the email is being saved.
             *
             * @param Email $email     Email being saved
             * @param int   $projectId Project id
             *
             * @return void
             */
            public function place(Email $email, int $projectId): void
            {
                throw new \RuntimeException('The project could not be placed.');
            }
        };
        $export     = $this->export();
        $connection = $this->em->getConnection();
        $level      = $connection->getTransactionNestingLevel();

        try {
            $this->importer([], $failing)->import($export, microtime(true));
            self::fail('The import did not fail.');
        } catch (\RuntimeException $exception) {
            self::assertSame('The project could not be placed.', $exception->getMessage());
        }

        $table = $this->em->getClassMetadata(DesignLink::class)->getTableName();
        self::assertSame($level, $connection->getTransactionNestingLevel());
        self::assertNull($connection->fetchOne('SELECT pending_hash FROM '.$table.' WHERE design_id = ?', [$export->designId]));
    }

    /**
     * The connection test names the plugin table when Mautic has not created it yet.
     *
     * @return void
     */
    public function testConnectionTestFindsAMissingTable(): void
    {
        $metadata = new ClassMetadata(DesignLink::class);
        $metadata->setPrimaryTable(['name' => 'rge_studio_designs_missing']);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($this->em->getConnection());
        $entityManager->method('getClassMetadata')->willReturn($metadata);

        $this->expectException(ConnectorConfigurationException::class);
        $this->expectExceptionMessage('The plugin table rge_studio_designs_missing is missing. Reload the plugins.');
        $this->importer([], null, new DesignLinkStore($entityManager))->checkConfiguration();
    }

    /**
     * Image copies end the image time after the request arrived. Only after a wait for an identical export do they
     * still get 10 seconds.
     *
     * @return void
     */
    public function testImageCopiesGetTenSecondsOnlyAfterAWait(): void
    {
        $settings = SettingsStub::create(['rge_studio_connector_user_id' => 1]);
        $images   = new class($this->client(), static::getContainer()->get(PathsHelper::class), $settings, static::getContainer()->get(ImageFiles::class)) extends ImageImporter {
            public float $deadline = 0.0;

            /**
             * Remember the deadline, then copy as usual.
             *
             * @param string $html     Email HTML
             * @param float  $deadline Unix time with microseconds when copying must stop
             *
             * @return ImageImportResult
             */
            public function import(string $html, float $deadline): ImageImportResult
            {
                $this->deadline = $deadline;

                return parent::import($html, $deadline);
            }
        };

        $now = microtime(true);
        $this->importer([], null, null, $images)->import($this->export(), $now);
        self::assertSame($now + 25.0, $images->deadline);

        $late = microtime(true) - 100.0;
        $this->importer([], null, null, $images)->import($this->export(['edit_url' => 'https://reallygoodemails.com/app/1/2/3/7654321/edit/message']), $late);
        self::assertSame($late + 25.0, $images->deadline);

        $store = new class($this->em) extends DesignLinkStore {
            private bool $busy = true;

            /**
             * Answer the first claim as in progress, then claim as usual.
             *
             * @param string             $designId     Design id
             * @param string             $hash         Hash of this export
             * @param int                $arrival      When the request arrived, in microseconds since 1970
             * @param \DateTimeImmutable $now          Current time
             * @param int                $claimSeconds Seconds after which an unfinished claim is ignored
             *
             * @return Claim
             */
            public function claim(string $designId, string $hash, int $arrival, \DateTimeImmutable $now, int $claimSeconds): Claim
            {
                if ($this->busy) {
                    $this->busy = false;

                    return new Claim(Claim::IN_PROGRESS, null);
                }

                return parent::claim($designId, $hash, $arrival, $now, $claimSeconds);
            }
        };
        $this->importer([], null, $store, $images)->import($this->export(['edit_url' => 'https://reallygoodemails.com/app/1/2/3/7777777/edit/message']), microtime(true) - 20.0);
        self::assertEqualsWithDelta(microtime(true) + 10.0, $images->deadline, 1.0);
    }

    /**
     * The arrival kept for a design is the request time in microseconds, rounded to the nearest one.
     *
     * @return void
     */
    public function testArrivalIsRoundedToTheMicrosecond(): void
    {
        $this->importer()->import($this->export(), 0.0000024);
        $this->importer()->import($this->export(['edit_url' => 'https://reallygoodemails.com/app/1/2/3/7654321/edit/message']), 0.0000026);

        $table    = $this->em->getClassMetadata(DesignLink::class)->getTableName();
        $arrivals = $this->em->getConnection()->fetchFirstColumn('SELECT last_arrival FROM '.$table.' WHERE design_id IN (?, ?) ORDER BY design_id', ['1234567', '7654321']);

        self::assertSame(['2', '3'], array_map(static fn (mixed $arrival): string => is_scalar($arrival) ? (string) $arrival : '', $arrivals));
    }

    /**
     * An email deleted behind the import's back is not updated, and the export becomes a new email.
     *
     * @return void
     */
    public function testDeletedEmailGetsANewOne(): void
    {
        $first = $this->importer()->import($this->export(), microtime(true));
        $this->em->getConnection()->executeStatement('DELETE FROM '.$this->em->getClassMetadata(Email::class)->getTableName().' WHERE id = ?', [$first->emailId]);

        $second = $this->importer()->import($this->export(['subject' => 'New subject']), microtime(true));

        self::assertSame(ImportResult::CREATED, $second->state);
        self::assertNotSame($first->emailId, $second->emailId);
    }

    /**
     * An email without problems has no description.
     *
     * @return void
     */
    public function testNoDescriptionWithoutProblems(): void
    {
        $result = $this->importer()->import($this->export(), microtime(true));

        $email = $this->email($result);
        self::assertSame(0, $result->problems);
        self::assertSame('Spring offer', $email->getName());
        self::assertNull($email->getDescription());
    }

    /**
     * An update without problems clears the description that an earlier import wrote.
     *
     * @return void
     */
    public function testUpdateWithoutProblemsClearsTheDescription(): void
    {
        $first = $this->importer()->import($this->export(['subject' => '', 'title' => '']), microtime(true));
        self::assertSame('[FIX EMAIL] The design has no subject.', $this->email($first)->getDescription());
        $this->em->clear();

        $second = $this->importer()->import($this->export(), microtime(true));

        $email = $this->email($second);
        self::assertSame(ImportResult::UPDATED, $second->state);
        self::assertSame($first->emailId, $second->emailId);
        self::assertSame('Spring offer', $email->getName());
        self::assertNull($email->getDescription());
    }

    /**
     * A design without a name is named after its id.
     *
     * @return void
     */
    public function testNameFallsBackToTheDesignId(): void
    {
        self::assertSame('RGE Studio design 1234567', $this->email($this->importer()->import($this->export(['name' => '']), microtime(true)))->getName());
    }

    /**
     * Long names and subjects are cut by characters, never in the middle of a letter.
     *
     * @return void
     */
    public function testLongTextIsCutByCharacters(): void
    {
        $email = $this->email($this->importer()->import($this->export(['name' => str_repeat('é', 300), 'subject' => str_repeat('é', 300)]), microtime(true)));

        self::assertSame(str_repeat('é', 190), $email->getName());
        self::assertSame(str_repeat('é', 190), $email->getSubject());
    }

    /**
     * Tags are read without regard to case or spaces, and one type tag alone is not a problem.
     *
     * @return void
     */
    public function testTypeTags(): void
    {
        $campaign = $this->importer()->import($this->export(['tags' => [' Mautic-Campaign ']]), microtime(true));
        $segment  = $this->importer()->import($this->export(['tags' => ['mautic-segment'], 'edit_url' => 'https://example.com/app/7654321']), microtime(true));

        self::assertSame('template', $this->email($campaign)->getEmailType());
        self::assertSame('list', $this->email($segment)->getEmailType());
        self::assertSame(0, $segment->problems);
    }

    /**
     * A design with the transactional tag needs no unsubscribe link, and its other problems are still flagged.
     *
     * @return void
     */
    public function testTransactionalDesignNeedsNoUnsubscribeLink(): void
    {
        $transactional = $this->importer()->import($this->export(['html' => '<p>Your password was changed</p>', 'tags' => ['Transactional', 'mautic-campaign']]), microtime(true));

        $email = $this->email($transactional);
        self::assertSame(ImportResult::CREATED, $transactional->state);
        self::assertSame(0, $transactional->problems);
        self::assertSame('Spring offer', $email->getName());
        self::assertNull($email->getDescription());
        self::assertSame('template', $email->getEmailType());

        $flagged = $this->importer()->import($this->export([
            'html'    => '<p>No link</p><a href="https://m.example.com/email/unsubscribe/abc">Old</a>',
            'subject' => '',
            'tags'    => ['transactional'],
        ]), microtime(true));
        self::assertSame('[FIX UNSUBSCRIBE] [FIX EMAIL] Spring offer', $this->email($flagged)->getName());
        self::assertSame(2, $flagged->problems);
    }

    /**
     * The import switches the email's setting on with the transactional tag and off without it, and leaves the email's
     * other settings alone.
     *
     * @return void
     */
    public function testTransactionalTagSwitchesTheEmailSetting(): void
    {
        $this->skipWithoutEmailSettings();

        $tagged = $this->importer()->import($this->export(['tags' => ['transactional']]), microtime(true));
        self::assertSame(self::SET_BY_TAG, $this->email($tagged)->getSettings());

        $this->changeSettings($tagged, ['color' => 'red', ...self::SET_BY_TAG]);
        $untagged = $this->importer()->import($this->export(['html' => '<p>No link</p>']), microtime(true));

        $email = $this->email($untagged);
        self::assertSame(ImportResult::UPDATED, $untagged->state);
        self::assertSame($tagged->emailId, $untagged->emailId);
        self::assertSame(['color' => 'red'], $email->getSettings());
        self::assertSame('[FIX UNSUBSCRIBE] Spring offer', $email->getName());
    }

    /**
     * The setting switched off by hand in Mautic stays off on every later export, and the missing link is flagged again.
     *
     * @return void
     */
    public function testSettingSwitchedOffByHandStaysOff(): void
    {
        $this->skipWithoutEmailSettings();
        $design = ['html' => '<p>No link</p>', 'tags' => ['transactional']];

        $first = $this->importer()->import($this->export($design), microtime(true));
        $this->changeSettings($first, ['allowSendingWithoutUnsubscribeLinkSetByTag' => true]);

        foreach (['Second subject', 'Third subject'] as $subject) {
            $result = $this->importer()->import($this->export([...$design, 'subject' => $subject]), microtime(true));
            $email  = $this->email($result);
            self::assertSame($first->emailId, $result->emailId);
            self::assertArrayNotHasKey('allowSendingWithoutUnsubscribeLink', $email->getSettings());
            self::assertSame('[FIX UNSUBSCRIBE] Spring offer', $email->getName());
        }
    }

    /**
     * The setting switched on by hand in Mautic stays on when a design without the tag is exported again, and the
     * missing link is not flagged.
     *
     * @return void
     */
    public function testSettingSwitchedOnByHandStaysOn(): void
    {
        $this->skipWithoutEmailSettings();

        $first = $this->importer()->import($this->export(['html' => '<p>No link</p>']), microtime(true));
        self::assertSame('[FIX UNSUBSCRIBE] Spring offer', $this->email($first)->getName());
        $this->changeSettings($first, ['allowSendingWithoutUnsubscribeLink' => true]);

        $second = $this->importer()->import($this->export(['html' => '<p>No link</p>', 'subject' => 'New subject']), microtime(true));

        $email = $this->email($second);
        self::assertSame($first->emailId, $second->emailId);
        self::assertSame(['allowSendingWithoutUnsubscribeLink' => true], $email->getSettings());
        self::assertSame('Spring offer', $email->getName());
        self::assertSame(0, $second->problems);
    }

    /**
     * Skip a test that needs emails that keep settings of plugins.
     *
     * @return void
     */
    private function skipWithoutEmailSettings(): void
    {
        if (!SendingWithoutLinkWriter::mauticHasEmailSettings()) {
            self::markTestSkipped('Emails of this Mautic keep no settings of plugins.');
        }
    }

    /**
     * Change the settings an imported email keeps for plugins, as a save in Mautic does.
     *
     * @param ImportResult         $result        Import result
     * @param array<string, mixed> $emailSettings New settings
     *
     * @return void
     */
    private function changeSettings(ImportResult $result, array $emailSettings): void
    {
        $email = $this->email($result);
        $email->setSettings($emailSettings);
        $this->em->persist($email);
        $this->em->flush();
        $this->em->clear();
    }

    /**
     * An update resets what the import owns and clears the send settings of the old type.
     *
     * @return void
     */
    public function testUpdateResetsWhatTheImportOwns(): void
    {
        $first = $this->importer()->import($this->export(['tags' => ['mautic-campaign']]), microtime(true));
        $email = $this->email($first);

        $segment = new LeadList();
        $segment->setName('Excluded');
        $segment->setAlias('rge-excluded');
        $segment->setPublicName('Excluded');
        $this->em->persist($segment);
        $email->addExcludedList($segment);
        $email->setPreheaderText('Typed in Mautic');
        $email->setPlainText('Old price, typed in Mautic');
        $email->setPublishUp(new \DateTime('+1 day'));
        $email->setPublishDown(new \DateTime('+2 days'));
        $email->setDateModified(new \DateTime('2020-01-01 00:00:00'));
        $admin = $this->em->find(User::class, 1);
        self::assertInstanceOf(User::class, $admin);
        $email->setCheckedOut(new \DateTime());
        $email->setCheckedOutBy($admin);
        $this->em->persist($email);
        $this->em->flush();
        self::assertNotNull($this->email($first)->getPublishDown());
        $this->em->clear();

        $second = $this->importer()->import($this->export(['subject' => 'New subject']), microtime(true));

        $updated = $this->email($second);
        self::assertSame(ImportResult::UPDATED, $second->state);
        self::assertSame($first->emailId, $second->emailId);
        self::assertSame('list', $updated->getEmailType());
        self::assertSame('New subject', $updated->getSubject());
        self::assertNull($updated->getPreheaderText());
        self::assertNull($updated->getPlainText());
        self::assertNull($updated->getPublishUp());
        self::assertNull($updated->getPublishDown());
        self::assertCount(0, $updated->getExcludedLists());
        self::assertGreaterThan(new \DateTime('2021-01-01'), $updated->getDateModified());
        self::assertNotNull($updated->getCheckedOut());
    }

    /**
     * An update that keeps the email's type leaves its send settings alone.
     *
     * @return void
     */
    public function testUpdateOfTheSameTypeKeepsTheSendSettings(): void
    {
        $first   = $this->importer()->import($this->export(), microtime(true));
        $email   = $this->email($first);
        $segment = new LeadList();
        $segment->setName('Kept');
        $segment->setAlias('rge-kept');
        $segment->setPublicName('Kept');
        $this->em->persist($segment);
        $email->addExcludedList($segment);
        $this->em->persist($email);
        $this->em->flush();
        $this->em->clear();

        $second = $this->importer()->import($this->export(['subject' => 'New subject']), microtime(true));

        $updated = $this->email($second);
        self::assertSame(ImportResult::UPDATED, $second->state);
        self::assertSame('list', $updated->getEmailType());
        self::assertSame('New subject', $updated->getSubject());
        self::assertCount(1, $updated->getExcludedLists());
    }

    /**
     * An email published behind the importer's back is read fresh from the database, so the export makes a
     * new email instead of changing the published one.
     *
     * @return void
     */
    public function testEmailPublishedMeanwhileIsReadFresh(): void
    {
        $importer = $this->importer();
        $first    = $importer->import($this->export(), microtime(true));
        $cached   = $this->em->find(Email::class, $first->emailId);
        self::assertInstanceOf(Email::class, $cached);
        self::assertFalse($cached->isPublished());
        $table = $this->em->getClassMetadata(Email::class)->getTableName();
        $this->connection->executeStatement('UPDATE '.$table.' SET is_published = 1 WHERE id = ?', [$first->emailId]);

        $second = $importer->import($this->export(['subject' => 'New subject']), microtime(true));

        self::assertSame(ImportResult::CREATED, $second->state);
        self::assertNotSame($first->emailId, $second->emailId);
    }

    /**
     * Where Mautic's email has a version and continued sending (after 5.2), an update raises the version by one
     * and a change of type stops continued sending.
     *
     * @return void
     */
    public function testUpdateRaisesTheVersionAndStopsContinuedSending(): void
    {
        if (!EmailImporter::emailHas('markForVersionIncrement') || !EmailImporter::emailHas('setContinueSending')) {
            self::markTestSkipped('This Mautic has no email version or continued sending.');
        }

        $first = $this->importer()->import($this->export(['tags' => ['mautic-campaign']]), microtime(true));
        $email = $this->email($first);
        $email->setContinueSending(true);
        $this->em->persist($email);
        $this->em->flush();
        $before = $this->email($first);
        self::assertTrue($before->getContinueSending());
        $version = $before->getVersion();
        $this->em->clear();

        $second = $this->importer()->import($this->export(['subject' => 'New subject']), microtime(true));

        $updated = $this->email($second);
        self::assertFalse($updated->getContinueSending());
        self::assertSame($version + 1, $updated->getVersion());
    }

    /**
     * The email features are found exactly where Mautic has them: on 7.2 and later, never on 5.2.
     *
     * @return void
     */
    public function testEmailFeaturesFollowTheMauticVersion(): void
    {
        $newer = class_exists(ProjectModel::class);

        self::assertSame($newer, EmailImporter::emailHas('markForVersionIncrement'));
        self::assertSame($newer, EmailImporter::emailHas('setContinueSending'));
        self::assertTrue(EmailImporter::emailHas('setPublishDown'));
        self::assertFalse(EmailImporter::emailHas('noSuchMethod'));
    }

    /**
     * A campaign email that an action sends stays a campaign email, and says why.
     *
     * @return void
     */
    public function testCampaignEmailSentByAnActionStaysACampaignEmail(): void
    {
        $first = $this->importer()->import($this->export(['tags' => ['mautic-campaign']]), microtime(true));
        $this->campaignStep((int) $first->emailId);

        $second = $this->importer()->import($this->export(['subject' => 'New subject']), microtime(true));

        $email = $this->email($second);
        self::assertSame('template', $email->getEmailType());
        self::assertStringEndsWith('[FIX EMAIL] It stays a campaign email, because a campaign, form or point action sends it.', (string) $email->getDescription());
    }

    /**
     * A segment email that an action already sends may still become a campaign email.
     *
     * @return void
     */
    public function testSegmentEmailSentByAnActionCanBecomeACampaignEmail(): void
    {
        $first = $this->importer()->import($this->export(), microtime(true));
        $form  = new Form();
        $form->setName('RGE Studio importer test');
        $form->setAlias('rgeimport');
        $this->em->persist($form);
        $action = new Action();
        $action->setForm($form);
        $action->setName('Send email');
        $action->setType('email.send.lead');
        $action->setProperties(['email' => $first->emailId]);
        $this->em->persist($action);
        $this->em->flush();

        $second = $this->importer()->import($this->export(['tags' => ['mautic-campaign']]), microtime(true));

        self::assertSame('template', $this->email($second)->getEmailType());
        self::assertSame(0, $second->problems);
    }

    /**
     * A link that is not a valid address is flagged.
     *
     * @return void
     */
    public function testInvalidLinkIsFlagged(): void
    {
        $result = $this->importer()->import($this->export(['html' => self::WORKING.'<a href="javascript:alert(1)">x</a>']), microtime(true));

        self::assertSame(1, $result->problems);
        self::assertSame('[FIX EMAIL] A link address is not valid: javascript:alert(1)', $this->email($result)->getDescription());
    }

    /**
     * A marker set to nothing leaves no gap in the name.
     *
     * @return void
     */
    public function testEmptyMarkerLeavesNoGap(): void
    {
        $result = $this->importer(['rge_studio_connector_marker_other' => ''])->import($this->export(['html' => '<p>No link</p>', 'subject' => '', 'title' => '']), microtime(true));

        self::assertSame(2, $result->problems);
        self::assertSame('[FIX UNSUBSCRIBE] Spring offer', $this->email($result)->getName());
    }

    /**
     * The email goes into the project with the configured name, created by the import user when missing.
     *
     * @return void
     */
    public function testEmailGoesIntoTheNamedProject(): void
    {
        $this->requireProjects();
        $other = new Project();
        $other->setName('Other project');
        $this->em->persist($other);
        $this->em->flush();

        $email = $this->email($this->importer()->import($this->export(), microtime(true)));

        $projects = $this->projects($email);
        self::assertCount(1, $projects);
        self::assertSame('RGE Studio', $projects[0]->getName());
        self::assertSame(1, $projects[0]->getCreatedBy());
    }

    /**
     * An update puts the email back into the import project when it left it, and never adds it twice.
     *
     * @return void
     */
    public function testUpdateAddsTheProjectOnlyWhenMissing(): void
    {
        $this->requireProjects();
        $first = $this->importer()->import($this->export(), microtime(true));
        $email = $this->email($first);
        foreach ($this->projects($email) as $project) {
            $email->removeProject($project);
        }
        $this->em->persist($email);
        $this->em->flush();
        self::assertCount(0, $this->projects($this->email($first)));

        foreach (['Second subject', 'Third subject'] as $subject) {
            $update = $this->importer()->import($this->export(['subject' => $subject]), microtime(true));
            self::assertSame(ImportResult::UPDATED, $update->state);
            self::assertSame($first->emailId, $update->emailId);

            $projects = $this->projects($this->email($first));
            self::assertCount(1, $projects);
            self::assertSame('RGE Studio', $projects[0]->getName());
        }
    }

    /**
     * The connection test checks the project setting, and every save puts the email into the project the
     * import prepared as the import user.
     *
     * @return void
     */
    public function testProjectIsPreparedAndPlacedOnEverySave(): void
    {
        $project = new class() implements ImportProject {
            /**
             * Calls received, in order.
             *
             * @var list<string>
             */
            public array $calls = [];

            /**
             * Record the check.
             *
             * @return void
             */
            public function check(): void
            {
                $this->calls[] = 'check';
            }

            /**
             * Record the user the project is prepared for.
             *
             * @param User $user Import user
             *
             * @return int
             */
            public function prepare(User $user): int
            {
                $this->calls[] = 'prepare '.$user->getId();

                return 42;
            }

            /**
             * Record the project an email is placed into, and whether the email is new.
             *
             * @param Email $email     Email being saved
             * @param int   $projectId Project id from prepare()
             *
             * @return void
             */
            public function place(Email $email, int $projectId): void
            {
                $this->calls[] = 'place '.$projectId.(null === $email->getId() ? ' new' : ' existing');
            }
        };
        $importer = $this->importer([], $project);

        $importer->checkConfiguration();
        $importer->import($this->export(), microtime(true));
        $importer->import($this->export(['subject' => 'New subject']), microtime(true));

        self::assertSame(['check', 'prepare 1', 'place 42 new', 'prepare 1', 'place 42 existing'], $project->calls);
    }

    /**
     * The email is saved as the import user, and the previous security token comes back afterwards.
     *
     * @return void
     */
    public function testSavesAsTheImportUserAndRestoresTheToken(): void
    {
        $storage  = static::getContainer()->get(TokenStorageInterface::class);
        $previous = new DummyToken();
        $storage->setToken($previous);

        $email = $this->email($this->importer()->import($this->export(), microtime(true)));

        self::assertSame($previous, $storage->getToken());
        self::assertSame(1, $email->getCreatedBy());
    }

    /**
     * A missing or wrong setting stops the import and the connection test with a clear reason.
     *
     * @dataProvider wrongSettings
     *
     * @param array<string, mixed> $parameters Settings to change
     * @param string               $message    Reason expected
     *
     * @return void
     */
    #[DataProvider('wrongSettings')]
    public function testWrongSettingsStopTheImport(array $parameters, string $message): void
    {
        $importer = $this->importer($parameters);

        try {
            $importer->checkConfiguration();
            self::fail('The connection test passed.');
        } catch (ConnectorConfigurationException $exception) {
            self::assertSame($message, $exception->getMessage());
        }

        $this->expectException(ConnectorConfigurationException::class);
        $this->expectExceptionMessage($message);
        $importer->import($this->export(), microtime(true));
    }

    /**
     * Settings that stop the import, with their reason.
     *
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function wrongSettings(): iterable
    {
        yield 'no user' => [['rge_studio_connector_user_id' => 0], 'No import user is set (rge_studio_connector_user_id).'];
        yield 'unknown user' => [['rge_studio_connector_user_id' => 999999], 'The import user does not exist (rge_studio_connector_user_id).'];
    }

    /**
     * Where Mautic has projects, an empty or too long project name stops the import and the connection test.
     *
     * @return void
     */
    public function testWrongProjectNameStopsTheImport(): void
    {
        $this->requireProjects();
        foreach ([' ', str_repeat('é', 192)] as $name) {
            $importer = $this->importer(['rge_studio_connector_project' => $name]);
            foreach ([fn () => $importer->checkConfiguration(), fn () => $importer->import($this->export(), microtime(true))] as $call) {
                try {
                    $call();
                    self::fail('The import project name was accepted.');
                } catch (ConnectorConfigurationException $exception) {
                    self::assertSame('The import project name must have 1 to 191 characters (rge_studio_connector_project).', $exception->getMessage());
                }
            }
        }
    }

    /**
     * A project name of exactly 191 characters is accepted.
     *
     * @return void
     */
    public function testProjectNameAtTheLimitIsAccepted(): void
    {
        $this->requireProjects();
        $this->importer(['rge_studio_connector_project' => str_repeat('é', 191)])->checkConfiguration();

        $this->addToAssertionCount(1);
    }

    /**
     * An identical export still running makes the import give up as busy at once when its wait is already over,
     * and wait first otherwise.
     *
     * @return void
     */
    public function testIdenticalExportStillRunningIsBusyAfterTheWait(): void
    {
        $export  = $this->export();
        $earlier = (int) round((microtime(true) - 10) * 1000000);
        static::getContainer()->get(DesignLinkStore::class)->claim($export->designId, $export->hash, $earlier, new \DateTimeImmutable('now', new \DateTimeZone('UTC')), 60);
        $importer = $this->importer(['rge_studio_connector_wait_seconds' => 1]);

        $late = microtime(true);
        try {
            $importer->import($export, $late - 5);
            self::fail('The import did not give up.');
        } catch (ImportBusyException) {
        }
        self::assertLessThan(0.5, microtime(true) - $late);

        $start = microtime(true);
        try {
            $importer->import($export, $start);
            self::fail('The import did not wait.');
        } catch (ImportBusyException $exception) {
            self::assertSame('An identical export of this design is still being imported.', $exception->getMessage());
        }
        self::assertGreaterThanOrEqual(0.9, microtime(true) - $start);
    }

    /**
     * An export that arrived before the one already applied is answered as superseded and leaves the email alone.
     *
     * @return void
     */
    public function testOlderExportArrivingLateIsSuperseded(): void
    {
        $now   = microtime(true);
        $newer = $this->importer()->import($this->export(['subject' => 'Newer subject']), $now);

        $older = $this->importer()->import($this->export(['subject' => 'Older subject']), $now - 10);

        self::assertSame(ImportResult::SUPERSEDED, $older->state);
        self::assertSame($newer->emailId, $older->emailId);
        self::assertSame('Newer subject', $this->email($newer)->getSubject());
    }

    /**
     * Skip the test when this Mautic has no projects (before 7.0).
     *
     * @return void
     */
    private function requireProjects(): void
    {
        if (!class_exists(ProjectModel::class)) {
            self::markTestSkipped('This Mautic has no projects.');
        }
    }

    /**
     * Projects the email is in.
     *
     * @param Email $email Email
     *
     * @return list<Project>
     */
    private function projects(Email $email): array
    {
        $projects = [];
        foreach ($email->getProjects() as $project) {
            self::assertInstanceOf(Project::class, $project);
            $projects[] = $project;
        }

        return $projects;
    }

    /**
     * Importer over the test database, with images answered by a mock client.
     *
     * @param array<string, mixed>     $parameters Settings to change
     * @param ImportProject|null       $project    Import project handler, by default the one for this Mautic
     * @param DesignLinkStore|null     $store      Design store, by default the container's
     * @param ImageImporter|null       $images     Image importer, by default one over a mock client
     * @param EmailSettingsFiller|null $filler     Language and tag rule filler, by default one over the test database
     *
     * @return EmailImporter
     */
    private function importer(array $parameters = [], ?ImportProject $project = null, ?DesignLinkStore $store = null, ?ImageImporter $images = null, ?EmailSettingsFiller $filler = null): EmailImporter
    {
        $container = static::getContainer();
        $settings  = SettingsStub::create(array_merge(['rge_studio_connector_user_id' => 1], $parameters));
        $actAs     = new ActAsUser($container->get(TokenStorageInterface::class));
        $project ??= class_exists(ProjectModel::class)
            ? new MauticImportProject($settings, $container->get(ProjectModel::class), $this->em, $container->get(ManagerRegistry::class), $actAs)
            : new NoImportProject();

        return new EmailImporter(
            $settings,
            $store ?? $container->get(DesignLinkStore::class),
            $images ?? new ImageImporter($this->client(), $container->get(PathsHelper::class), $settings, $container->get(ImageFiles::class)),
            new UnsubscribeLinkChecker($settings, UnsubscribeLinkChecker::mauticHasHeaderRule()),
            $container->get(EmailUsage::class),
            $container->get(EmailModel::class),
            $project,
            $container->get(UserModel::class),
            $actAs,
            new LinkChecker(),
            $this->em,
            $filler ?? $this->filler($settings),
            new SendingWithoutLinkWriter($settings, SendingWithoutLinkWriter::mauticHasEmailSettings()),
        );
    }

    /**
     * Language and tag rule filler over the given settings.
     *
     * @param ConnectorSettings $settings Plugin settings
     *
     * @return EmailSettingsFiller
     */
    private function filler(ConnectorSettings $settings): EmailSettingsFiller
    {
        $store = new TagRuleStore($this->em);

        return new EmailSettingsFiller(new DesignLanguageReader($settings), new TagRuleMatcher($store, $settings), new RuleValuesWriter($this->em), $store);
    }

    /**
     * The email language follows the design's Language setting on create and on update.
     *
     * @return void
     */
    public function testLanguageFollowsTheDesign(): void
    {
        $first = $this->importer()->import($this->export(['html' => '<html lang="es-ES"><body>'.self::WORKING.'</body></html>']), microtime(true));
        self::assertSame('es', $this->email($first)->getLanguage());
        self::assertSame(0, $first->problems);

        $second = $this->importer()->import($this->export(['html' => '<html lang="pt-BR"><body>'.self::WORKING.'</body></html>', 'subject' => 'Nova oferta']), microtime(true));
        self::assertSame(ImportResult::UPDATED, $second->state);
        self::assertSame('pt_BR', $this->email($second)->getLanguage());
    }

    /**
     * A language Mautic does not know leaves the language as it is and flags the email.
     *
     * @return void
     */
    public function testUnknownLanguageIsFlagged(): void
    {
        $result = $this->importer()->import($this->export(['html' => '<html lang="xx"><body>'.self::WORKING.'</body></html>']), microtime(true));

        $email = $this->email($result);
        self::assertSame('en', $email->getLanguage());
        self::assertSame('[FIX EMAIL] Spring offer', $email->getName());
        self::assertStringContainsString('[FIX EMAIL] The design language "xx" is not a language Mautic knows, so the email language was not set.', (string) $email->getDescription());
    }

    /**
     * A new email gets the settings of the rules for its tags, the language rule winning setting by setting.
     *
     * @return void
     */
    public function testTagRulesFillANewEmail(): void
    {
        $category = $this->category('Press');
        $store    = new TagRuleStore($this->em);
        $store->insertRule($this->rule('pr', '', 'Press team', 'press@example.com', 'reply@example.com', $category->getId()), 'Admin User', new \DateTimeImmutable());
        $store->insertRule($this->rule('pr', 'es', 'Equipo de prensa', null, null, null), 'Admin User', new \DateTimeImmutable());

        $result = $this->importer()->import($this->export([
            'html' => '<html lang="es"><body>'.self::WORKING.'</body></html>',
            'tags' => ['PR', 'mautic-campaign'],
        ]), microtime(true));

        $email = $this->email($result);
        self::assertSame(0, $result->problems);
        self::assertSame('template', $email->getEmailType());
        self::assertSame('Equipo de prensa', $email->getFromName());
        self::assertSame('press@example.com', $email->getFromAddress());
        self::assertSame('reply@example.com', $email->getReplyToAddress());
        self::assertSame($category->getId(), $email->getCategory()?->getId());
        self::assertNull($email->getDescription());
        self::assertSame('Equipo de prensa', $store->emailRuleValues((int) $email->getId())->value(RuleValues::FROM_NAME));
    }

    /**
     * A wrong tag fixed in RGE Studio fixes the email on the next export, and a value changed by hand stays.
     *
     * @return void
     */
    public function testFixedTagUndoesTheWrongValues(): void
    {
        $category = $this->category('Press');
        $store    = new TagRuleStore($this->em);
        $store->insertRule($this->rule('pr', '', 'Press team', 'press@example.com', 'reply@example.com', $category->getId()), 'Admin User', new \DateTimeImmutable());
        $store->insertRule($this->rule('news', '', 'Newsletter', null, null, null), 'Admin User', new \DateTimeImmutable());

        $first = $this->importer()->import($this->export(['tags' => ['pr']]), microtime(true));
        $email = $this->email($first);
        $email->setReplyToAddress('typed@example.com');
        $this->em->persist($email);
        $this->em->flush();
        $this->em->clear();

        $second = $this->importer()->import($this->export(['tags' => ['news'], 'subject' => 'Fixed tag']), microtime(true));

        $emailAfterFix = $this->email($second);
        self::assertSame(ImportResult::UPDATED, $second->state);
        self::assertSame('Newsletter', $emailAfterFix->getFromName());
        self::assertNull($emailAfterFix->getFromAddress());
        self::assertSame('typed@example.com', $emailAfterFix->getReplyToAddress());
        self::assertNull($emailAfterFix->getCategory());
        self::assertSame([
            RuleValues::FROM_NAME        => 'Newsletter',
            RuleValues::FROM_ADDRESS     => null,
            RuleValues::REPLY_TO_ADDRESS => 'reply@example.com',
            RuleValues::CATEGORY_ID      => null,
            RuleValues::SEGMENT_IDS      => null,
        ], $store->emailRuleValues((int) $emailAfterFix->getId())->toRow());
    }

    /**
     * Rules for one tag in several languages give each language's segment email its own segment, a re-export keeps
     * segments changed by hand, and a campaign email gets none.
     *
     * @return void
     */
    public function testTagRulesSetTheSegmentsOfEachLanguage(): void
    {
        $german  = $this->segment('Affiliates DE');
        $spanish = $this->segment('Affiliates ES');
        $hand    = $this->segment('Typed in Mautic');
        $store   = new TagRuleStore($this->em);
        $store->insertRule($this->rule('affiliates', 'de', null, null, null, null, [(int) $german->getId()]), 'Admin User', new \DateTimeImmutable());
        $store->insertRule($this->rule('affiliates', 'es', null, null, null, null, [(int) $spanish->getId()]), 'Admin User', new \DateTimeImmutable());

        $germanResult = $this->importer()->import($this->export([
            'html' => '<html lang="de"><body>'.self::WORKING.'</body></html>',
            'tags' => ['affiliates'],
        ]), microtime(true));
        $spanishResult = $this->importer()->import($this->export([
            'html'     => '<html lang="es"><body>'.self::WORKING.'</body></html>',
            'tags'     => ['affiliates'],
            'edit_url' => 'https://reallygoodemails.com/app/1/2/3/7654321/edit/message',
        ]), microtime(true));

        self::assertSame(0, $germanResult->problems);
        self::assertSame([$german->getId()], $this->segmentIdsOf($this->email($germanResult)));
        self::assertSame([$spanish->getId()], $this->segmentIdsOf($this->email($spanishResult)));
        self::assertSame([(int) $german->getId()], $store->emailRuleValues((int) $germanResult->emailId)->segmentIds());

        $germanEmail = $this->email($germanResult);
        $handList    = $this->em->find(LeadList::class, $hand->getId());
        self::assertInstanceOf(LeadList::class, $handList);
        $germanEmail->setLists([$handList]);
        $this->em->persist($germanEmail);
        $this->em->flush();

        $second = $this->importer()->import($this->export([
            'html'    => '<html lang="de"><body>'.self::WORKING.'</body></html>',
            'tags'    => ['affiliates'],
            'subject' => 'Second',
        ]), microtime(true));
        self::assertSame(ImportResult::UPDATED, $second->state);
        self::assertSame([$hand->getId()], $this->segmentIdsOf($this->email($second)));

        $campaign = $this->importer()->import($this->export([
            'html'     => '<html lang="de"><body>'.self::WORKING.'</body></html>',
            'tags'     => ['affiliates', 'mautic-campaign'],
            'edit_url' => 'https://reallygoodemails.com/app/1/2/3/5555555/edit/message',
        ]), microtime(true));
        self::assertSame('template', $this->email($campaign)->getEmailType());
        self::assertSame([], $this->segmentIdsOf($this->email($campaign)));
        self::assertSame(0, $campaign->problems);
    }

    /**
     * A category the rules wrote that is deleted later, which empties it without saving the email, is set again from
     * the rules on the next export. The exports before that saved the email themselves, which is no edit by hand.
     *
     * @return void
     */
    public function testDeletedCategoryIsSetAgain(): void
    {
        $old   = $this->category('Old');
        $new   = $this->category('New');
        $store = new TagRuleStore($this->em);
        $id    = $store->insertRule($this->rule('pr', '', null, null, null, $old->getId()), 'Admin User', new \DateTimeImmutable());

        $this->importer()->import($this->export(['tags' => ['pr']]), microtime(true));
        $this->waitForTheNextSecond();
        $second = $this->importer()->import($this->export(['tags' => ['pr'], 'subject' => 'Second']), microtime(true));
        self::assertSame(ImportResult::UPDATED, $second->state);
        self::assertSame($old->getId(), $this->email($second)->getCategory()?->getId());
        $this->deleteCategory($old);
        $this->pointRuleTo($store, $id, (int) $new->getId());

        $third = $this->importer()->import($this->export(['tags' => ['pr'], 'subject' => 'Third']), microtime(true));

        self::assertSame($new->getId(), $this->email($third)->getCategory()?->getId());
        self::assertSame($new->getId(), $store->emailRuleValues((int) $third->emailId)->value(RuleValues::CATEGORY_ID));
    }

    /**
     * A category set by hand in the email form stays when the rules' category is deleted, also on the exports after that,
     * which save the email themselves.
     *
     * @return void
     */
    public function testHandCategoryStaysWhenTheRulesCategoryIsDeleted(): void
    {
        $old   = $this->category('Old');
        $new   = $this->category('New');
        $hand  = $this->category('Hand');
        $store = new TagRuleStore($this->em);
        $id    = $store->insertRule($this->rule('pr', '', null, null, null, $old->getId()), 'Admin User', new \DateTimeImmutable());

        $first = $this->importer()->import($this->export(['tags' => ['pr', 'mautic-campaign']]), microtime(true));
        $this->editInForm((int) $first->emailId, ['emailform[category]' => (string) $hand->getId()]);
        $this->deleteCategory($old);
        $this->pointRuleTo($store, $id, (int) $new->getId());

        foreach (['Second', 'Third'] as $subject) {
            $result = $this->importer()->import($this->export(['tags' => ['pr', 'mautic-campaign'], 'subject' => $subject]), microtime(true));

            self::assertSame(ImportResult::UPDATED, $result->state);
            self::assertSame($hand->getId(), $this->email($result)->getCategory()?->getId());
            self::assertSame(RuleValues::DELETED_CATEGORY_ID, $store->emailRuleValues((int) $result->emailId)->value(RuleValues::CATEGORY_ID));
        }
    }

    /**
     * A category emptied by hand stays empty when it is deleted later, on every export after that.
     *
     * @dataProvider placesOfAnEdit
     *
     * @param bool $isThroughApi Whether the edit goes through Mautic's API instead of its email form
     *
     * @return void
     */
    #[DataProvider('placesOfAnEdit')]
    public function testCategoryEmptiedByHandStaysEmptyWhenItIsDeleted(bool $isThroughApi): void
    {
        $old   = $this->category('Old');
        $new   = $this->category('New');
        $store = new TagRuleStore($this->em);
        $id    = $store->insertRule($this->rule('pr', '', null, null, null, $old->getId()), 'Admin User', new \DateTimeImmutable());

        $first = $this->importer()->import($this->export(['tags' => ['pr', 'mautic-campaign']]), microtime(true));
        self::assertSame($old->getId(), $this->email($first)->getCategory()?->getId());
        if ($isThroughApi) {
            $this->editThroughApi('PUT', (int) $first->emailId, ['name' => 'Spring offer', 'subject' => 'Typed in Mautic', 'emailType' => 'template', 'customHtml' => self::WORKING, 'language' => 'en', 'publicPreview' => false]);
        } else {
            $this->editInForm((int) $first->emailId, ['emailform[category]' => '']);
        }
        self::assertNull($this->email($first)->getCategory());
        $this->deleteCategory($old);
        $this->pointRuleTo($store, $id, (int) $new->getId());

        foreach (['Second', 'Third'] as $subject) {
            $result = $this->importer()->import($this->export(['tags' => ['pr', 'mautic-campaign'], 'subject' => $subject]), microtime(true));

            self::assertSame(ImportResult::UPDATED, $result->state);
            self::assertNull($this->email($result)->getCategory());
            self::assertSame(RuleValues::DELETED_CATEGORY_ID, $store->emailRuleValues((int) $result->emailId)->value(RuleValues::CATEGORY_ID));
        }
    }

    /**
     * A segment taken off the email by hand stays off when it is deleted later, on every export after that.
     *
     * @dataProvider placesOfAnEdit
     *
     * @param bool $isThroughApi Whether the edit goes through Mautic's API instead of its email form
     *
     * @return void
     */
    #[DataProvider('placesOfAnEdit')]
    public function testSegmentRemovedByHandStaysRemovedWhenItIsDeleted(bool $isThroughApi): void
    {
        $kept    = $this->segment('Kept');
        $removed = $this->segment('Removed');
        $added   = $this->segment('Added');
        $store   = new TagRuleStore($this->em);
        $id      = $store->insertRule($this->rule('pr', '', null, null, null, null, [(int) $kept->getId(), (int) $removed->getId()]), 'Admin User', new \DateTimeImmutable());

        $first = $this->importer()->import($this->export(['tags' => ['pr']]), microtime(true));
        self::assertSame([$kept->getId(), $removed->getId()], $this->segmentIdsOf($this->email($first)));
        if ($isThroughApi) {
            $this->editThroughApi('PATCH', (int) $first->emailId, ['lists' => [(int) $kept->getId()]]);
        } else {
            $this->editInForm((int) $first->emailId, ['emailform[lists]' => [(int) $kept->getId()]]);
        }
        self::assertSame([$kept->getId()], $this->segmentIdsOf($this->email($first)));
        $this->deleteSegment($removed);
        $store->deleteRule($id);
        $store->insertRule($this->rule('pr', '', null, null, null, null, [(int) $kept->getId(), (int) $added->getId()]), 'Admin User', new \DateTimeImmutable());

        foreach (['Second', 'Third'] as $subject) {
            $result = $this->importer()->import($this->export(['tags' => ['pr'], 'subject' => $subject]), microtime(true));

            self::assertSame(ImportResult::UPDATED, $result->state);
            self::assertSame([$kept->getId()], $this->segmentIdsOf($this->email($result)));
        }
    }

    /**
     * Places where a person can edit an email.
     *
     * @return iterable<string, array{bool}>
     */
    public static function placesOfAnEdit(): iterable
    {
        yield 'email form' => [false];
        yield 'API' => [true];
    }

    /**
     * A segment the rules wrote that is deleted later, which takes it off the email without saving it, is replaced by the
     * segments the rules give now: neither the export that created the email nor the deletion is an edit by hand.
     *
     * @return void
     */
    public function testDeletedSegmentIsReplacedWhenNobodyEditedTheEmail(): void
    {
        $kept    = $this->segment('Kept');
        $deleted = $this->segment('Deleted');
        $added   = $this->segment('Added');
        $store   = new TagRuleStore($this->em);
        $id      = $store->insertRule($this->rule('pr', '', null, null, null, null, [(int) $kept->getId(), (int) $deleted->getId()]), 'Admin User', new \DateTimeImmutable());

        $first = $this->importer()->import($this->export(['tags' => ['pr']]), microtime(true));
        $this->waitForTheNextSecond();
        $this->deleteSegment($deleted);
        self::assertSame([$kept->getId()], $this->segmentIdsOf($this->email($first)));
        $store->deleteRule($id);
        $store->insertRule($this->rule('pr', '', null, null, null, null, [(int) $kept->getId(), (int) $added->getId()]), 'Admin User', new \DateTimeImmutable());

        $second = $this->importer()->import($this->export(['tags' => ['pr'], 'subject' => 'Second']), microtime(true));

        self::assertSame(ImportResult::UPDATED, $second->state);
        self::assertSame([$kept->getId(), $added->getId()], $this->segmentIdsOf($this->email($second)));
    }

    /**
     * Two tags that disagree flag the email and leave that setting empty.
     *
     * @return void
     */
    public function testDisagreeingTagsAreFlagged(): void
    {
        $store = new TagRuleStore($this->em);
        $store->insertRule($this->rule('pr', '', 'Press team', null, null, null), 'Admin User', new \DateTimeImmutable());
        $store->insertRule($this->rule('news', '', 'Newsletter', null, null, null), 'Admin User', new \DateTimeImmutable());

        $result = $this->importer()->import($this->export(['tags' => ['pr', 'news']]), microtime(true));

        $email = $this->email($result);
        self::assertNull($email->getFromName());
        self::assertSame('[FIX EMAIL] Spring offer', $email->getName());
        self::assertStringContainsString('[FIX EMAIL] The tag rules for news and pr disagree on the From name, so it was not set.', (string) $email->getDescription());
    }

    /**
     * The connection test names a missing tag rule table.
     *
     * @return void
     */
    public function testConnectionTestFindsAMissingRuleTable(): void
    {
        $missingMetadata = new ClassMetadata(TagRule::class);
        $missingMetadata->setPrimaryTable(['name' => 'rge_studio_tag_rules_missing']);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($this->em->getConnection());
        $entityManager->method('getClassMetadata')->willReturnMap([
            [TagRule::class, $missingMetadata],
            [EmailRuleValues::class, $this->em->getClassMetadata(EmailRuleValues::class)],
            [TagRuleSegment::class, $this->em->getClassMetadata(TagRuleSegment::class)],
            [EmailRuleSegment::class, $this->em->getClassMetadata(EmailRuleSegment::class)],
        ]);
        $settings = SettingsStub::create(['rge_studio_connector_user_id' => 1]);
        $store    = new TagRuleStore($entityManager);
        $filler   = new EmailSettingsFiller(new DesignLanguageReader($settings), new TagRuleMatcher($store, $settings), new RuleValuesWriter($this->em), $store);

        $this->expectException(ConnectorConfigurationException::class);
        $this->expectExceptionMessage('The plugin table rge_studio_tag_rules_missing is missing. Mautic creates it when the plugins are reloaded after the plugin is installed or updated.');
        $this->importer([], null, null, null, $filler)->checkConfiguration();
    }

    /**
     * Delete a category as Mautic does: its emails lose it through the foreign key, without being saved.
     *
     * @param Category $category Category to delete
     *
     * @return void
     */
    private function deleteCategory(Category $category): void
    {
        $this->em->getConnection()->executeStatement('DELETE FROM '.$this->em->getClassMetadata(Category::class)->getTableName().' WHERE id = ?', [$category->getId()]);
        $this->em->clear();
    }

    /**
     * Point a stored rule to another category.
     *
     * @param TagRuleStore $store      Tag rule tables
     * @param int          $ruleId     Rule id
     * @param int          $categoryId Category id
     *
     * @return void
     */
    private function pointRuleTo(TagRuleStore $store, int $ruleId, int $categoryId): void
    {
        $rule = $store->ruleById($ruleId);
        self::assertNotNull($rule);
        $rule->setCategoryId($categoryId);
        self::assertTrue($store->updateRule($rule, 'Admin User', new \DateTimeImmutable()));
    }

    /**
     * Delete a segment with Mautic's own model, which takes it off its emails without saving them.
     *
     * @param LeadList $segment Segment to delete
     *
     * @return void
     */
    private function deleteSegment(LeadList $segment): void
    {
        $this->em->clear();
        $storedSegment = $this->em->find(LeadList::class, $segment->getId());
        self::assertInstanceOf(LeadList::class, $storedSegment);
        static::getContainer()->get(ListModel::class)->deleteEntity($storedSegment);
        $this->em->clear();
    }

    /**
     * Change an email in Mautic's email form and save it, as a person does, in a later second than the last export.
     *
     * @param int                             $emailId     Email id
     * @param array<string, string|list<int>> $fieldValues Values by form field name
     *
     * @return void
     */
    private function editInForm(int $emailId, array $fieldValues): void
    {
        $this->waitForTheNextSecond();
        $this->em->clear();
        $this->client->request('GET', '/s/emails/edit/'.$emailId);
        $this->client->submitForm('Save & Close', $fieldValues);
        self::assertResponseIsSuccessful();
    }

    /**
     * Change an email through Mautic's API, in a later second than the last export.
     *
     * @param string               $method      PATCH for some fields, PUT for the whole email
     * @param int                  $emailId     Email id
     * @param array<string, mixed> $fieldValues Values by API field name
     *
     * @return void
     */
    private function editThroughApi(string $method, int $emailId, array $fieldValues): void
    {
        $this->waitForTheNextSecond();
        $this->em->clear();
        $this->client->request($method, '/api/emails/'.$emailId.'/edit', $fieldValues, [], $this->clientServer);
        self::assertResponseIsSuccessful();
    }

    /**
     * Wait for a later second, since Mautic keeps its dates in whole seconds.
     *
     * @return void
     */
    private function waitForTheNextSecond(): void
    {
        $second = time();
        while (time() === $second) {
            usleep(10000);
        }
    }

    /**
     * Saved email category.
     *
     * @param string $title Title
     *
     * @return Category
     */
    private function category(string $title): Category
    {
        $category = new Category();
        $category->setTitle($title);
        $category->setAlias(strtolower($title));
        $category->setBundle('email');
        $category->setIsPublished(true);
        $this->em->persist($category);
        $this->em->flush();

        return $category;
    }

    /**
     * One tag rule, not saved.
     *
     * @param string      $tag            Tag
     * @param string      $language       Language, empty for any
     * @param string|null $fromName       From name
     * @param string|null $fromAddress    From address
     * @param string|null $replyToAddress Reply-To address
     * @param int|null    $categoryId     Category id
     * @param list<int>   $segmentIds     Segment ids
     *
     * @return TagRule
     */
    private function rule(string $tag, string $language, ?string $fromName, ?string $fromAddress, ?string $replyToAddress, ?int $categoryId, array $segmentIds = []): TagRule
    {
        $rule = new TagRule();
        $rule->setTag($tag);
        $rule->setLanguage($language);
        $rule->setFromName($fromName);
        $rule->setFromAddress($fromAddress);
        $rule->setReplyToAddress($replyToAddress);
        $rule->setCategoryId($categoryId);
        $rule->setSegmentIds($segmentIds);

        return $rule;
    }

    /**
     * Saved segment.
     *
     * @param string $name Name
     *
     * @return LeadList
     */
    private function segment(string $name): LeadList
    {
        $segment = new LeadList();
        $segment->setName($name);
        $segment->setAlias('rge-'.strtolower(str_replace(' ', '-', $name)));
        $segment->setPublicName($name);
        $this->em->persist($segment);
        $this->em->flush();

        return $segment;
    }

    /**
     * Ids of an email's segments, in ascending order.
     *
     * @param Email $email Email
     *
     * @return list<int|null>
     */
    private function segmentIdsOf(Email $email): array
    {
        $segmentIds = [];
        foreach ($email->getLists() as $segment) {
            $segmentIds[] = $segment->getId();
        }
        sort($segmentIds);

        return $segmentIds;
    }

    /**
     * Mock client that answers 404 for addresses holding "missing" and a PNG image for the others.
     *
     * @return MockHttpClient
     */
    private function client(): MockHttpClient
    {
        return new MockHttpClient(static fn (string $method, string $url): MockResponse => str_contains($url, 'missing')
            ? new MockResponse('', ['http_code' => 404])
            : new MockResponse(self::PNG));
    }

    /**
     * Export shaped like the Custom Connector's.
     *
     * @param array<string, mixed> $changes Keys to change
     *
     * @return DesignExport
     */
    private function export(array $changes = []): DesignExport
    {
        return (new DesignExportParser())->parse((string) json_encode(array_merge([
            'name'          => 'Spring offer',
            'html'          => self::WORKING,
            'template_type' => 'email',
            'subject'       => 'Our spring offer',
            'preheader'     => 'Twenty percent off',
            'status'        => 'in_review',
            'edit_url'      => 'https://reallygoodemails.com/app/1/2/3/1234567/edit/message',
            'tags'          => [],
        ], $changes)));
    }

    /**
     * Email an import result points to, read fresh from the database.
     *
     * @param ImportResult $result Import result
     *
     * @return Email
     */
    private function email(ImportResult $result): Email
    {
        $this->em->clear();
        $email = $this->em->find(Email::class, $result->emailId);
        self::assertInstanceOf(Email::class, $email);

        return $email;
    }

    /**
     * Campaign step that sends the email.
     *
     * @param int $emailId Email id
     *
     * @return void
     */
    private function campaignStep(int $emailId): void
    {
        $campaign = new Campaign();
        $campaign->setName('RGE Studio importer test');
        $this->em->persist($campaign);

        $event = new Event();
        $event->setCampaign($campaign);
        $event->setName('Send email');
        $event->setType('email.send');
        $event->setEventType(Event::TYPE_ACTION);
        $event->setTriggerMode('immediate');
        $event->setProperties(['email' => $emailId]);
        $event->setChannel('email');
        $event->setChannelId($emailId);
        $this->em->persist($event);
        $this->em->flush();
    }
}
