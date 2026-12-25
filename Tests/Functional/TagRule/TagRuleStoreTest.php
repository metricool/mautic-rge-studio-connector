<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Functional\TagRule;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Mautic\CoreBundle\Entity\AuditLog;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Email;
use MauticPlugin\RgeStudioConnectorBundle\Entity\EmailRuleSegment;
use MauticPlugin\RgeStudioConnectorBundle\Entity\EmailRuleValues;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRule;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRuleSegment;
use MauticPlugin\RgeStudioConnectorBundle\Import\ConnectorConfigurationException;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\RuleValues;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\TagRuleStore;
use PHPUnit\Framework\Attributes\DataProvider;

final class TagRuleStoreTest extends MauticMysqlTestCase
{
    /**
     * A new rule is inserted with who saved it and when, then updated in place.
     *
     * @return void
     */
    public function testSaveInsertsThenUpdates(): void
    {
        $store = $this->store();
        $rule  = $this->rule('pr', 'es', 'Prensa', 'prensa@example.com', null, 4);

        $id = $store->insertRule($rule, 'Admin User', new \DateTimeImmutable('2026-12-09 19:30:00', new \DateTimeZone('Europe/Madrid')));

        $storedRule = $store->ruleById($id);
        self::assertNotNull($storedRule);
        self::assertSame($id, $storedRule->getId());
        self::assertSame('pr', $storedRule->getTag());
        self::assertSame('es', $storedRule->getLanguage());
        self::assertSame('Prensa', $storedRule->getFromName());
        self::assertSame('prensa@example.com', $storedRule->getFromAddress());
        self::assertNull($storedRule->getReplyToAddress());
        self::assertSame(4, $storedRule->getCategoryId());
        self::assertSame('Admin User', $storedRule->getModifiedBy());
        self::assertSame('2026-12-09 18:30:00', $storedRule->getDateModified()?->format('Y-m-d H:i:s'));

        $storedRule->setReplyToAddress('reply@example.com');
        $storedRule->setFromName(null);
        self::assertTrue($store->updateRule($storedRule, str_repeat('é', 200), new \DateTimeImmutable('2026-12-10 08:00:00', new \DateTimeZone('UTC'))));

        $ruleAfterUpdate = $store->ruleById($id);
        self::assertNotNull($ruleAfterUpdate);
        self::assertNull($ruleAfterUpdate->getFromName());
        self::assertSame('reply@example.com', $ruleAfterUpdate->getReplyToAddress());
        self::assertSame(str_repeat('é', 191), $ruleAfterUpdate->getModifiedBy());
        self::assertCount(1, $store->allRules());
    }

    /**
     * An update that changes nothing still finds its rule, and an update of a rule deleted meanwhile says so.
     *
     * @return void
     */
    public function testUpdateOfAnUnchangedOrDeletedRule(): void
    {
        $store = $this->store();
        $now   = new \DateTimeImmutable('2026-12-10 08:00:00', new \DateTimeZone('UTC'));
        $id    = $store->insertRule($this->rule('pr', '', 'Press', null, null, null), 'Admin User', $now);
        $rule  = $store->ruleById($id);
        self::assertNotNull($rule);

        self::assertTrue($store->updateRule($rule, 'Admin User', $now));

        $store->deleteRule($id);
        self::assertFalse($store->updateRule($rule, 'Admin User', $now));
        self::assertSame([], $store->allRules());
    }

    /**
     * Rules come by tag, then language, the rules for any language first.
     *
     * @return void
     */
    public function testAllRulesAreOrdered(): void
    {
        $store = $this->store();
        foreach ([['pr', 'pt_BR'], ['news', ''], ['pr', ''], ['pr', 'es']] as [$tag, $language]) {
            $store->insertRule($this->rule($tag, $language, 'Name', null, null, null), 'Admin User', new \DateTimeImmutable());
        }

        self::assertSame(['news', 'pr', 'pr (es)', 'pr (pt_BR)'], array_map(static fn (TagRule $rule): string => $rule->label(), $store->allRules()));
    }

    /**
     * Only rules whose tag is exactly one of the given tags are returned, and tags that differ only by an accent are
     * two tags, even in the same language.
     *
     * @return void
     */
    public function testRulesForTagsMatchExactly(): void
    {
        $store = $this->store();
        foreach (['prensa', 'news', 'other'] as $tag) {
            $store->insertRule($this->rule($tag, '', 'Name', null, null, null), 'Admin User', new \DateTimeImmutable());
        }

        self::assertSame([], $store->rulesForTags([]));
        self::assertSame(['news', 'prensa'], array_map(static fn (TagRule $rule): string => $rule->getTag(), $store->rulesForTags(['prensa', 'news', 'missing'])));
        self::assertSame([], $store->rulesForTags(['prénsa', 'missing']));

        $store->insertRule($this->rule('prénsa', '', 'Accented', null, null, null), 'Admin User', new \DateTimeImmutable());

        self::assertSame(['Name'], array_map(static fn (TagRule $rule): ?string => $rule->getFromName(), $store->rulesForTags(['prensa'])));
        self::assertSame(['Accented'], array_map(static fn (TagRule $rule): ?string => $rule->getFromName(), $store->rulesForTags(['prénsa'])));
        self::assertFalse($store->hasOtherRule($this->rule('prénsa', 'es', 'Other', null, null, null)));
    }

    /**
     * Another rule with the same tag and language is found, the rule itself and other languages are not.
     *
     * @return void
     */
    public function testHasOtherRule(): void
    {
        $store = $this->store();
        $id    = $store->insertRule($this->rule('pr', 'es', 'Prensa', null, null, null), 'Admin User', new \DateTimeImmutable());

        self::assertTrue($store->hasOtherRule($this->rule('pr', 'es', 'Other', null, null, null)));
        self::assertFalse($store->hasOtherRule($this->rule('pr', '', 'Other', null, null, null)));
        self::assertFalse($store->hasOtherRule($this->rule('news', 'es', 'Other', null, null, null)));

        $storedRule = $store->ruleById($id);
        self::assertNotNull($storedRule);
        self::assertFalse($store->hasOtherRule($storedRule));
    }

    /**
     * The database itself rejects a second rule for the same tag and language.
     *
     * @return void
     */
    public function testDuplicateIsRejectedByTheTable(): void
    {
        $store = $this->store();
        $store->insertRule($this->rule('pr', 'es', 'Prensa', null, null, null), 'Admin User', new \DateTimeImmutable());

        $this->expectException(UniqueConstraintViolationException::class);
        $store->insertRule($this->rule('pr', 'es', 'Other', null, null, null), 'Admin User', new \DateTimeImmutable());
    }

    /**
     * Deleting removes the rule once.
     *
     * @return void
     */
    public function testDelete(): void
    {
        $store = $this->store();
        $id    = $store->insertRule($this->rule('pr', '', 'Press', null, null, null), 'Admin User', new \DateTimeImmutable());

        self::assertTrue($store->deleteRule($id));
        self::assertNull($store->ruleById($id));
        self::assertFalse($store->deleteRule($id));
    }

    /**
     * The values written into an email are kept and replaced, and an email never written into has none.
     *
     * @return void
     */
    public function testEmailRuleValues(): void
    {
        $store = $this->store();
        self::assertSame(RuleValues::none()->toRow(), $store->emailRuleValues(77)->toRow());

        $store->saveEmailRuleValues(77, RuleValues::fromRow([RuleValues::FROM_NAME => 'Press', RuleValues::CATEGORY_ID => 4, RuleValues::SEGMENT_IDS => '9,3']), new \DateTimeImmutable('2026-12-09 19:30:00', new \DateTimeZone('Europe/Madrid')));
        self::assertSame([
            RuleValues::FROM_NAME        => 'Press',
            RuleValues::FROM_ADDRESS     => null,
            RuleValues::REPLY_TO_ADDRESS => null,
            RuleValues::CATEGORY_ID      => 4,
            RuleValues::SEGMENT_IDS      => '3,9',
        ], $store->emailRuleValues(77)->toRow());
        $store->saveEmailRuleValues(78, RuleValues::fromRow([RuleValues::SEGMENT_IDS => '5']), new \DateTimeImmutable());

        $store->saveEmailRuleValues(77, RuleValues::fromRow([RuleValues::REPLY_TO_ADDRESS => 'reply@example.com']), new \DateTimeImmutable('2026-12-10 08:00:00', new \DateTimeZone('UTC')));
        self::assertSame([
            RuleValues::FROM_NAME        => null,
            RuleValues::FROM_ADDRESS     => null,
            RuleValues::REPLY_TO_ADDRESS => 'reply@example.com',
            RuleValues::CATEGORY_ID      => null,
            RuleValues::SEGMENT_IDS      => null,
        ], $store->emailRuleValues(77)->toRow());
        self::assertSame([5], $store->emailRuleValues(78)->segmentIds());

        $table = $this->em->getClassMetadata(EmailRuleValues::class)->getTableName();
        self::assertSame('2026-12-10 08:00:00', $this->em->getConnection()->fetchOne('SELECT date_modified FROM '.$table.' WHERE email_id = 77'));
        self::assertEquals([77, 78], $this->em->getConnection()->fetchFirstColumn('SELECT email_id FROM '.$table.' ORDER BY email_id'));
    }

    /**
     * Segments written into an email without other values are kept too.
     *
     * @return void
     */
    public function testEmailSegmentsWithoutOtherValues(): void
    {
        $store = $this->store();
        $store->saveEmailRuleValues(91, RuleValues::fromRow([RuleValues::SEGMENT_IDS => [4, 2]]), new \DateTimeImmutable());

        self::assertSame([RuleValues::SEGMENT_IDS => '2,4'], array_filter($store->emailRuleValues(91)->toRow(), static fn (mixed $value): bool => null !== $value));
    }

    /**
     * An email counts as saved since the rules wrote into it when its modified date or its newest save in the audit log
     * is later, and also when one of the two is missing. The rules wrote at 10:00:05.
     *
     * @dataProvider savesOfAnEmail
     *
     * @param string|null                       $modifiedAt   Modified date of the email, null for none
     * @param list<array{string, string, bool}> $auditEntries Action, date and whether it is this email's, by entry
     * @param bool                              $isSavedSince Whether the email counts as saved since
     *
     * @return void
     */
    #[DataProvider('savesOfAnEmail')]
    public function testEmailSavedSinceTheRulesWrote(?string $modifiedAt, array $auditEntries, bool $isSavedSince): void
    {
        $store   = $this->store();
        $emailId = $this->emailModifiedAt($modifiedAt);
        foreach ($auditEntries as [$action, $addedAt, $isThisEmail]) {
            $this->saveAuditEntry($isThisEmail ? $emailId : $emailId + 1, $action, $addedAt);
        }
        self::assertTrue($store->isEmailSavedSinceRulesWrote($emailId));

        $store->saveEmailRuleValues($emailId, RuleValues::none(), new \DateTimeImmutable('2026-12-25 11:00:05', new \DateTimeZone('Europe/Madrid')));

        self::assertSame($isSavedSince, $store->isEmailSavedSinceRulesWrote($emailId));

        $this->em->getConnection()->executeStatement('UPDATE '.$this->em->getClassMetadata(EmailRuleValues::class)->getTableName().' SET date_modified = NULL');

        self::assertTrue($store->isEmailSavedSinceRulesWrote($emailId));
    }

    /**
     * Saves of an email around the moment the rules wrote into it.
     *
     * @return iterable<string, array{string|null, list<array{string, string, bool}>, bool}>
     */
    public static function savesOfAnEmail(): iterable
    {
        yield 'created by the export' => ['2026-12-25 10:00:05', [['create', '2026-12-25 10:00:05', true]], false];
        yield 'updated by the export' => ['2026-12-25 10:00:04', [['create', '2026-12-25 09:00:00', true], ['update', '2026-12-25 10:00:04', true]], false];
        yield 'edited since' => ['2026-12-25 10:00:05', [['create', '2026-12-25 10:00:05', true], ['update', '2026-12-25 10:00:06', true]], true];
        yield 'edited since and downloaded' => ['2026-12-25 10:00:05', [['update', '2026-12-25 10:00:06', true], ['export', '2026-12-25 10:00:07', true]], true];
        yield 'modified date moved since' => ['2026-12-25 10:00:06', [['create', '2026-12-25 10:00:05', true]], true];
        yield 'downloaded since' => ['2026-12-25 10:00:05', [['create', '2026-12-25 10:00:05', true], ['export', '2026-12-25 10:00:06', true]], false];
        yield 'another email edited since' => ['2026-12-25 10:00:05', [['create', '2026-12-25 10:00:05', true], ['update', '2026-12-25 10:00:06', false]], false];
        yield 'audit log emptied since' => ['2026-12-25 10:00:05', [], true];
        yield 'no modified date' => [null, [['create', '2026-12-25 10:00:05', true]], true];
    }

    /**
     * A rule's segments are saved with it, replaced on update, read back with every way of reading rules, and deleted
     * with it, while the segments of other rules stay.
     *
     * @return void
     */
    public function testRuleSegments(): void
    {
        $store = $this->store();
        $rule  = $this->rule('news', 'de', null, null, null, null);
        $rule->setSegmentIds([12, 4]);
        $id    = $store->insertRule($rule, 'Admin User', new \DateTimeImmutable());
        $other = $this->rule('news', '', 'Newsletter', null, null, null);
        $other->setSegmentIds([4]);
        $otherId = $store->insertRule($other, 'Admin User', new \DateTimeImmutable());

        $storedRule = $this->storedRule($store, $id);
        self::assertSame([4, 12], $storedRule->getSegmentIds());
        self::assertSame([[4], [4, 12]], array_map(static fn (TagRule $rule): array => $rule->getSegmentIds(), $store->allRules()));
        self::assertSame([[4], [4, 12]], array_map(static fn (TagRule $rule): array => $rule->getSegmentIds(), $store->rulesForTags(['news'])));

        $storedRule->setSegmentIds([7]);
        self::assertTrue($store->updateRule($storedRule, 'Admin User', new \DateTimeImmutable()));
        self::assertSame([7], $this->storedRule($store, $id)->getSegmentIds());

        $storedRule->setSegmentIds([]);
        self::assertTrue($store->updateRule($storedRule, 'Admin User', new \DateTimeImmutable()));
        self::assertSame([], $this->storedRule($store, $id)->getSegmentIds());

        $storedRule->setSegmentIds([8]);
        $store->updateRule($storedRule, 'Admin User', new \DateTimeImmutable());
        self::assertTrue($store->deleteRule($id));
        self::assertEquals([['rule_id' => $otherId, 'segment_id' => 4]], $this->ruleSegmentRows());

        $storedRule->setSegmentIds([9]);
        self::assertFalse($store->updateRule($storedRule, 'Admin User', new \DateTimeImmutable()));
        self::assertEquals([['rule_id' => $otherId, 'segment_id' => 4]], $this->ruleSegmentRows());
    }

    /**
     * Both tables exist after the plugin is installed.
     *
     * @return void
     */
    public function testCheckTablesPasses(): void
    {
        $this->store()->checkTables();
        $this->addToAssertionCount(1);
    }

    /**
     * A missing table is named.
     *
     * @dataProvider entities
     *
     * @param class-string $entity Entity whose table goes missing
     *
     * @return void
     */
    #[DataProvider('entities')]
    public function testCheckTablesNamesTheMissingTable(string $entity): void
    {
        $missingMetadata = new ClassMetadata($entity);
        $missingMetadata->setPrimaryTable(['name' => 'rge_studio_missing_table']);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($this->em->getConnection());
        $entityManager->method('getClassMetadata')->willReturnMap(array_map(
            fn (array $entityRow): array => [$entityRow[0], $entityRow[0] === $entity ? $missingMetadata : $this->em->getClassMetadata($entityRow[0])],
            iterator_to_array(self::entities(), false)
        ));

        $this->expectException(ConnectorConfigurationException::class);
        $this->expectExceptionMessage('The plugin table rge_studio_missing_table is missing. Mautic creates it when the plugins are reloaded after the plugin is installed or updated.');
        (new TagRuleStore($entityManager))->checkTables();
    }

    /**
     * Entities of the four tag rule tables.
     *
     * @return iterable<string, array{class-string}>
     */
    public static function entities(): iterable
    {
        yield 'rules' => [TagRule::class];
        yield 'written values' => [EmailRuleValues::class];
        yield 'rule segments' => [TagRuleSegment::class];
        yield 'written segments' => [EmailRuleSegment::class];
    }

    /**
     * Save an email with the given modified date and return its id.
     *
     * @param string|null $modifiedAt Modified date in UTC, null for none
     *
     * @return int
     */
    private function emailModifiedAt(?string $modifiedAt): int
    {
        $email = new Email();
        $email->setName('Spring offer');
        $email->setEmailType('template');
        if (null !== $modifiedAt) {
            $email->setDateModified(new \DateTime($modifiedAt, new \DateTimeZone('UTC')));
        }
        $this->em->persist($email);
        $this->em->flush();

        return (int) $email->getId();
    }

    /**
     * Save an entry of an email in Mautic's audit log.
     *
     * @param int    $emailId Email id
     * @param string $action  What was done to the email
     * @param string $addedAt When, in UTC
     *
     * @return void
     */
    private function saveAuditEntry(int $emailId, string $action, string $addedAt): void
    {
        $entry = new AuditLog();
        $entry->setUserId(1);
        $entry->setUserName('Admin User');
        $entry->setBundle('email');
        $entry->setObject('email');
        $entry->setObjectId($emailId);
        $entry->setAction($action);
        $entry->setDetails([]);
        $entry->setDateAdded(new \DateTime($addedAt, new \DateTimeZone('UTC')));
        $entry->setIpAddress('127.0.0.1');
        $this->em->persist($entry);
        $this->em->flush();
    }

    /**
     * Rule read back from the store, which must exist.
     *
     * @param TagRuleStore $store Store
     * @param int          $id    Rule id
     *
     * @return TagRule
     */
    private function storedRule(TagRuleStore $store, int $id): TagRule
    {
        $rule = $store->ruleById($id);
        self::assertNotNull($rule);

        return $rule;
    }

    /**
     * Rows of the rule segments table, by rule and segment.
     *
     * @return list<array<string, mixed>>
     */
    private function ruleSegmentRows(): array
    {
        return $this->em->getConnection()->fetchAllAssociative(
            'SELECT rule_id, segment_id FROM '.$this->em->getClassMetadata(TagRuleSegment::class)->getTableName().' ORDER BY rule_id, segment_id'
        );
    }

    /**
     * Store over the test database.
     *
     * @return TagRuleStore
     */
    private function store(): TagRuleStore
    {
        return new TagRuleStore($this->em);
    }

    /**
     * One rule, not saved.
     *
     * @param string      $tag            Tag
     * @param string      $language       Language, empty for any
     * @param string|null $fromName       From name
     * @param string|null $fromAddress    From address
     * @param string|null $replyToAddress Reply-To address
     * @param int|null    $categoryId     Category id
     *
     * @return TagRule
     */
    private function rule(string $tag, string $language, ?string $fromName, ?string $fromAddress, ?string $replyToAddress, ?int $categoryId): TagRule
    {
        $rule = new TagRule();
        $rule->setTag($tag);
        $rule->setLanguage($language);
        $rule->setFromName($fromName);
        $rule->setFromAddress($fromAddress);
        $rule->setReplyToAddress($replyToAddress);
        $rule->setCategoryId($categoryId);

        return $rule;
    }
}
