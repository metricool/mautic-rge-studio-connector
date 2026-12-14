<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Functional\TagRule;

use Mautic\CategoryBundle\Entity\Category;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Email;
use Mautic\LeadBundle\Entity\LeadList;
use MauticPlugin\RgeStudioConnectorBundle\Settings\ConnectorSettings;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\RuleValues;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\RuleValuesWriter;

final class RuleValuesWriterTest extends MauticMysqlTestCase
{
    /**
     * An email without settings gets every value, and the rules own them all.
     *
     * @return void
     */
    public function testEmptyEmailGetsEveryValue(): void
    {
        $category = $this->category('Press', 'email');
        $email    = new Email();
        $problems = $this->problems();

        $keptValues = (new RuleValuesWriter($this->em))->write($email, $this->values('Press', 'press@example.com', 'reply@example.com', $category->getId()), RuleValues::none(), $problems);

        self::assertSame('Press', $email->getFromName());
        self::assertSame('press@example.com', $email->getFromAddress());
        self::assertSame('reply@example.com', $email->getReplyToAddress());
        self::assertSame($category, $email->getCategory());
        self::assertSame($this->values('Press', 'press@example.com', 'reply@example.com', $category->getId())->toRow(), $keptValues->toRow());
        self::assertSame($this->problems(), $problems);
    }

    /**
     * A value changed by hand since the last export stays, and the rules' earlier value is kept for it.
     *
     * @return void
     */
    public function testHandValueStays(): void
    {
        $old      = $this->category('Old', 'email');
        $hand     = $this->category('Hand', 'global');
        $new      = $this->category('New', 'email');
        $email    = $this->email('Typed in Mautic', 'press@example.com', 'typed@example.com', $hand);
        $problems = $this->problems();

        $keptValues = (new RuleValuesWriter($this->em))->write(
            $email,
            $this->values('News', 'news@example.com', 'reply@example.com', $new->getId()),
            $this->values('Press', 'press@example.com', 'reply-old@example.com', $old->getId()),
            $problems
        );

        self::assertSame('Typed in Mautic', $email->getFromName());
        self::assertSame('news@example.com', $email->getFromAddress());
        self::assertSame('typed@example.com', $email->getReplyToAddress());
        self::assertSame($hand, $email->getCategory());
        self::assertSame($this->values('Press', 'news@example.com', 'reply-old@example.com', $old->getId())->toRow(), $keptValues->toRow());
    }

    /**
     * A value emptied by hand after the rules wrote it stays empty on every later export.
     *
     * @return void
     */
    public function testEmptiedValueStaysEmpty(): void
    {
        $category = $this->category('Press', 'email');
        $email    = $this->email(null, 'press@example.com', null, null);
        $writer   = new RuleValuesWriter($this->em);
        $rules    = $this->values('Press', 'press@example.com', 'reply@example.com', $category->getId());
        $problems = $this->problems();

        $keptValues = $writer->write($email, $rules, $rules, $problems);

        self::assertNull($email->getFromName());
        self::assertNull($email->getReplyToAddress());
        self::assertNull($email->getCategory());
        self::assertSame($rules->toRow(), $keptValues->toRow());

        $writer->write($email, $rules, $keptValues, $problems);
        self::assertNull($email->getFromName());
        self::assertNull($email->getCategory());
        self::assertSame('press@example.com', $email->getFromAddress());

        $withoutRule = $writer->write($email, RuleValues::none(), $keptValues, $problems);
        self::assertNull($email->getFromAddress());
        self::assertSame('Press', $withoutRule->value(RuleValues::FROM_NAME));
        self::assertSame($category->getId(), $withoutRule->value(RuleValues::CATEGORY_ID));
        self::assertNull($withoutRule->value(RuleValues::FROM_ADDRESS));

        $writer->write($email, $rules, $withoutRule, $problems);
        self::assertNull($email->getFromName());
        self::assertNull($email->getCategory());
        self::assertSame('press@example.com', $email->getFromAddress());
    }

    /**
     * A value the rules wrote before and no longer give is emptied, which fixes a wrong tag.
     *
     * @return void
     */
    public function testValueNoLongerGivenIsEmptied(): void
    {
        $category = $this->category('Press', 'email');
        $email    = $this->email('Press', 'press@example.com', 'reply@example.com', $category);
        $problems = $this->problems();

        $keptValues = (new RuleValuesWriter($this->em))->write($email, RuleValues::none(), $this->values('Press', 'press@example.com', 'reply@example.com', $category->getId()), $problems);

        self::assertNull($email->getFromName());
        self::assertNull($email->getFromAddress());
        self::assertNull($email->getReplyToAddress());
        self::assertNull($email->getCategory());
        self::assertSame(RuleValues::none()->toRow(), $keptValues->toRow());
    }

    /**
     * A value set by hand that equals what the rules give now becomes owned by the rules.
     *
     * @return void
     */
    public function testHandValueEqualToTheRuleIsOwned(): void
    {
        $email    = $this->email('Press', null, null, null);
        $problems = $this->problems();

        $keptValues = (new RuleValuesWriter($this->em))->write($email, $this->values('Press', null, null, null), RuleValues::none(), $problems);

        self::assertSame('Press', $email->getFromName());
        self::assertSame('Press', $keptValues->value(RuleValues::FROM_NAME));
    }

    /**
     * A category that is missing, unpublished or for something else than emails is not set and is reported.
     *
     * @return void
     */
    public function testUnusableCategoryIsReported(): void
    {
        $unpublished = $this->category('Hidden', 'email', false);
        $pages       = $this->category('Pages', 'page');
        $writer      = new RuleValuesWriter($this->em);

        foreach ([999999, $unpublished->getId(), $pages->getId()] as $id) {
            $email    = new Email();
            $problems = $this->problems();
            $keptValues    = $writer->write($email, $this->values(null, null, null, $id), RuleValues::none(), $problems);

            self::assertNull($email->getCategory());
            self::assertNull($keptValues->value(RuleValues::CATEGORY_ID));
            self::assertSame(['The tag rule category '.$id.' no longer exists, is unpublished or is not for emails, so the category was not set.'], $problems[ConnectorSettings::MARKER_OTHER]);
        }
    }

    /**
     * A category the rules wrote before is emptied when the rules now give one that cannot be used.
     *
     * @return void
     */
    public function testOwnedCategoryIsEmptiedWhenTheNewOneIsUnusable(): void
    {
        $category = $this->category('Press', 'email');
        $email    = $this->email(null, null, null, $category);
        $problems = $this->problems();

        (new RuleValuesWriter($this->em))->write($email, $this->values(null, null, null, 999999), $this->values(null, null, null, $category->getId()), $problems);

        self::assertNull($email->getCategory());
        self::assertCount(1, $problems[ConnectorSettings::MARKER_OTHER]);
    }

    /**
     * A category the rules wrote that was deleted since, which empties the email's category in Mautic without saving
     * the email, is no hand change: the email gets the category the rules give now, or the rules' category is reported
     * when it is the deleted one. Without being told the email was not saved since, the writer keeps it empty.
     *
     * @return void
     */
    public function testDeletedCategoryIsNoHandChange(): void
    {
        [$deletedId, $new] = $this->deletedAndNewCategory();
        $writer            = new RuleValuesWriter($this->em);

        $email      = new Email();
        $problems   = $this->problems();
        $keptValues = $writer->write($email, $this->values(null, null, null, $new->getId()), $this->values(null, null, null, $deletedId), $problems, false);

        self::assertSame($new, $email->getCategory());
        self::assertSame($new->getId(), $keptValues->value(RuleValues::CATEGORY_ID));
        self::assertSame($this->problems(), $problems);

        $email      = new Email();
        $problems   = $this->problems();
        $keptValues = $writer->write($email, $this->values(null, null, null, $deletedId), $this->values(null, null, null, $deletedId), $problems, false);

        self::assertNull($email->getCategory());
        self::assertNull($keptValues->value(RuleValues::CATEGORY_ID));
        self::assertSame(['The tag rule category '.$deletedId.' no longer exists, is unpublished or is not for emails, so the category was not set.'], $problems[ConnectorSettings::MARKER_OTHER]);

        $email      = new Email();
        $problems   = $this->problems();
        $keptValues = $writer->write($email, $this->values(null, null, null, $new->getId()), $this->values(null, null, null, $deletedId), $problems);

        self::assertNull($email->getCategory());
        self::assertSame(RuleValues::DELETED_CATEGORY_ID, $keptValues->value(RuleValues::CATEGORY_ID));
    }

    /**
     * Once the email was saved after the rules wrote into it, a category set by hand stays, and so does one emptied by
     * hand later, even when the rules' category was deleted meanwhile, on every later export: the deleted category is
     * kept as DELETED_CATEGORY_ID, which no email category matches. A hand category equal to the rules' becomes theirs.
     *
     * @return void
     */
    public function testHandCategoryStaysAfterTheRulesCategoryIsDeleted(): void
    {
        [$deletedId, $new] = $this->deletedAndNewCategory();
        $hand              = $this->category('Hand', 'email');
        $writer            = new RuleValuesWriter($this->em);
        $rules             = $this->values(null, null, null, $new->getId());

        $email      = $this->email(null, null, null, $hand);
        $problems   = $this->problems();
        $keptValues = $writer->write($email, $rules, $this->values(null, null, null, $deletedId), $problems);

        self::assertSame($hand, $email->getCategory());
        self::assertSame(RuleValues::DELETED_CATEGORY_ID, $keptValues->value(RuleValues::CATEGORY_ID));

        $email->setCategory(null);
        $keptValues = $writer->write($email, $rules, $keptValues, $problems);

        self::assertNull($email->getCategory());
        self::assertSame(RuleValues::DELETED_CATEGORY_ID, $keptValues->value(RuleValues::CATEGORY_ID));

        $keptValues = $writer->write($email, $rules, RuleValues::fromRow($keptValues->toRow()), $problems, false);

        self::assertNull($email->getCategory());
        self::assertSame(RuleValues::DELETED_CATEGORY_ID, $keptValues->value(RuleValues::CATEGORY_ID));
        self::assertSame($this->problems(), $problems);

        $email->setCategory($new);
        $keptValues = $writer->write($email, $rules, $keptValues, $problems);

        self::assertSame($new, $email->getCategory());
        self::assertSame($new->getId(), $keptValues->value(RuleValues::CATEGORY_ID));
    }

    /**
     * A rule value saved before rules were limited to 191 characters, longer than the email column, is not set and is
     * reported, while one of 191 characters is set.
     *
     * @return void
     */
    public function testValueLongerThanTheEmailColumnIsReported(): void
    {
        $longName    = str_repeat('n', 192);
        $longAddress = str_repeat('a', 180).'@example.com';
        $email       = new Email();
        $problems    = $this->problems();

        $keptValues = (new RuleValuesWriter($this->em))->write($email, $this->values($longName, $longAddress, str_repeat('r', 179).'@example.com', null), RuleValues::none(), $problems);

        self::assertNull($email->getFromName());
        self::assertNull($email->getFromAddress());
        self::assertSame(str_repeat('r', 179).'@example.com', $email->getReplyToAddress());
        self::assertNull($keptValues->value(RuleValues::FROM_NAME));
        self::assertSame([
            'The tag rule From name has more than the 191 characters an email takes, so it was not set.',
            'The tag rule From address has more than the 191 characters an email takes, so it was not set.',
        ], $problems[ConnectorSettings::MARKER_OTHER]);

        $accentedName = str_repeat('é', 191);
        $problems     = $this->problems();
        (new RuleValuesWriter($this->em))->write($email, $this->values($accentedName, null, null, null), RuleValues::none(), $problems);

        self::assertSame($accentedName, $email->getFromName());
        self::assertSame($this->problems(), $problems);
    }

    /**
     * A segment email gets the segments the rules give, and the rules own them.
     *
     * @return void
     */
    public function testSegmentEmailGetsTheRuleSegments(): void
    {
        $german   = $this->segment('German');
        $austrian = $this->segment('Austrian');
        $email    = $this->segmentEmail([]);
        $problems = $this->problems();

        $keptValues = (new RuleValuesWriter($this->em))->write($email, $this->segmentValues([$austrian, $german]), RuleValues::none(), $problems);

        self::assertSame($this->segmentIdsOf([$german, $austrian]), $this->emailSegmentIds($email));
        self::assertSame($this->segmentIdsOf([$german, $austrian]), $keptValues->segmentIds());
        self::assertSame($this->problems(), $problems);
    }

    /**
     * A campaign email gets no segments, since Mautic removes them when it saves one, and the rules keep none for it.
     *
     * @return void
     */
    public function testCampaignEmailGetsNoSegments(): void
    {
        $email = new Email();
        $email->setEmailType('template');
        $problems = $this->problems();

        $keptValues = (new RuleValuesWriter($this->em))->write($email, $this->segmentValues([$this->segment('German')]), RuleValues::none(), $problems);

        self::assertSame([], $this->emailSegmentIds($email));
        self::assertNull($keptValues->value(RuleValues::SEGMENT_IDS));
        self::assertSame($this->problems(), $problems);
    }

    /**
     * Segments changed by hand stay, emptied included, on every later export with or without a matching rule, and the
     * rules' earlier segments are kept for them. Segments the rules gave before and no longer give are removed.
     *
     * @return void
     */
    public function testHandSegmentsStay(): void
    {
        $old    = $this->segment('Old');
        $new    = $this->segment('New');
        $hand   = $this->segment('Hand');
        $writer   = new RuleValuesWriter($this->em);
        $email    = $this->segmentEmail([$hand]);
        $problems = $this->problems();

        $keptValues = $writer->write($email, $this->segmentValues([$new]), $this->segmentValues([$old]), $problems);

        self::assertSame($this->segmentIdsOf([$hand]), $this->emailSegmentIds($email));
        self::assertSame($this->segmentIdsOf([$old]), $keptValues->segmentIds());

        $email->setLists([]);
        $keptValues = $writer->write($email, $this->segmentValues([$new]), $keptValues, $problems);
        self::assertSame([], $this->emailSegmentIds($email));
        self::assertSame($this->segmentIdsOf([$old]), $keptValues->segmentIds());

        $keptValues = $writer->write($email, RuleValues::none(), $keptValues, $problems);
        self::assertSame([], $this->emailSegmentIds($email));
        self::assertSame($this->segmentIdsOf([$old]), $keptValues->segmentIds());

        $email      = $this->segmentEmail([$old]);
        $keptValues = $writer->write($email, RuleValues::none(), $this->segmentValues([$old]), $problems);
        self::assertSame([], $this->emailSegmentIds($email));
        self::assertNull($keptValues->value(RuleValues::SEGMENT_IDS));
        self::assertSame($this->problems(), $problems);
    }

    /**
     * Segments set by hand that equal the ones the rules give now become the rules' again.
     *
     * @return void
     */
    public function testHandSegmentsEqualToTheRuleAreOwned(): void
    {
        $german   = $this->segment('German');
        $email    = $this->segmentEmail([$german]);
        $problems = $this->problems();

        $keptValues = (new RuleValuesWriter($this->em))->write($email, $this->segmentValues([$german]), RuleValues::none(), $problems);

        self::assertSame($this->segmentIdsOf([$german]), $this->emailSegmentIds($email));
        self::assertSame($this->segmentIdsOf([$german]), $keptValues->segmentIds());
    }

    /**
     * A segment the rules give that no longer exists or is unpublished is not added and is reported, and the others are
     * still added.
     *
     * @return void
     */
    public function testUnusableSegmentsAreReported(): void
    {
        $german      = $this->segment('German');
        $unpublished = $this->segment('Hidden', false);
        $email       = $this->segmentEmail([]);
        $problems    = $this->problems();

        $keptValues = (new RuleValuesWriter($this->em))->write($email, RuleValues::fromRow([RuleValues::SEGMENT_IDS => [$german->getId(), $unpublished->getId(), 999999]]), RuleValues::none(), $problems);

        self::assertSame($this->segmentIdsOf([$german]), $this->emailSegmentIds($email));
        self::assertSame($this->segmentIdsOf([$german]), $keptValues->segmentIds());
        self::assertSame([
            'The tag rule segment '.$unpublished->getId().' no longer exists or is unpublished, so it was not added.',
            'The tag rule segment 999999 no longer exists or is unpublished, so it was not added.',
        ], $problems[ConnectorSettings::MARKER_OTHER]);
    }

    /**
     * A segment the rules wrote that was deleted since, which removes it from its emails without saving them, is no hand
     * change while the email was not saved since: the email gets the segments the rules give now.
     *
     * @return void
     */
    public function testDeletedSegmentIsNoHandChange(): void
    {
        $kept      = $this->segment('Kept');
        $deleted   = $this->segment('Deleted');
        $deletedId = (int) $deleted->getId();
        $new       = $this->segment('New');
        $this->em->remove($deleted);
        $this->em->flush();
        $email    = $this->segmentEmail([$kept]);
        $problems = $this->problems();

        $keptValues = (new RuleValuesWriter($this->em))->write(
            $email,
            $this->segmentValues([$kept, $new]),
            RuleValues::fromRow([RuleValues::SEGMENT_IDS => [$kept->getId(), $deletedId]]),
            $problems,
            false
        );

        self::assertSame($this->segmentIdsOf([$kept, $new]), $this->emailSegmentIds($email));
        self::assertSame($this->segmentIdsOf([$kept, $new]), $keptValues->segmentIds());
        self::assertSame($this->problems(), $problems);
    }

    /**
     * Once the email was saved after the rules wrote into it, segments emptied or set by hand stay when the rules'
     * segment was deleted meanwhile, on every later export: the deletion is kept as DELETED_SEGMENT_ID, which no email
     * segment matches. Hand segments equal to the rules' become theirs again.
     *
     * @return void
     */
    public function testHandSegmentsStayAfterTheRulesSegmentIsDeleted(): void
    {
        $deleted   = $this->segment('Deleted');
        $deletedId = (int) $deleted->getId();
        $kept      = $this->segment('Kept');
        $new       = $this->segment('New');
        $this->em->remove($deleted);
        $this->em->flush();
        $writer   = new RuleValuesWriter($this->em);
        $rules    = $this->segmentValues([$new]);
        $email    = $this->segmentEmail([]);
        $problems = $this->problems();

        $keptValues = $writer->write($email, $rules, RuleValues::fromRow([RuleValues::SEGMENT_IDS => [$deletedId]]), $problems);

        self::assertSame([], $this->emailSegmentIds($email));
        self::assertSame([RuleValues::DELETED_SEGMENT_ID], $keptValues->segmentIds());

        $keptValues = $writer->write($email, $rules, $keptValues, $problems, false);

        self::assertSame([], $this->emailSegmentIds($email));
        self::assertSame([RuleValues::DELETED_SEGMENT_ID], $keptValues->segmentIds());

        $email      = $this->segmentEmail([$kept]);
        $keptValues = $writer->write($email, $rules, RuleValues::fromRow([RuleValues::SEGMENT_IDS => [$deletedId, $kept->getId()]]), $problems);

        self::assertSame($this->segmentIdsOf([$kept]), $this->emailSegmentIds($email));
        self::assertSame([RuleValues::DELETED_SEGMENT_ID, (int) $kept->getId()], $keptValues->segmentIds());

        $keptValues = $writer->write($email, $rules, $keptValues, $problems, false);

        self::assertSame($this->segmentIdsOf([$kept]), $this->emailSegmentIds($email));
        self::assertSame([RuleValues::DELETED_SEGMENT_ID, (int) $kept->getId()], $keptValues->segmentIds());

        $email->setLists([$new]);
        $keptValues = $writer->write($email, $rules, $keptValues, $problems, false);

        self::assertSame($this->segmentIdsOf([$new]), $this->emailSegmentIds($email));
        self::assertSame($this->segmentIdsOf([$new]), $keptValues->segmentIds());
        self::assertSame($this->problems(), $problems);
    }

    /**
     * On Mautic 7 a deleted segment stays in the database with a deletion date: it counts as gone on the email, in the
     * rules' earlier segments and in the rules, where it is reported.
     *
     * @return void
     */
    public function testSegmentDeletedWithADateCountsAsGone(): void
    {
        if (!(new \ReflectionClass(LeadList::class))->hasMethod('setDeleted')) {
            self::markTestSkipped('Mautic 5 deletes segments from the database.');
        }

        $kept    = $this->segment('Kept');
        $deleted = $this->segment('Deleted');
        $deleted->setDeleted(new \DateTime());
        $this->em->flush();
        $email    = $this->segmentEmail([$kept, $deleted]);
        $problems = $this->problems();

        $keptValues = (new RuleValuesWriter($this->em))->write($email, $this->segmentValues([$kept, $deleted]), $this->segmentValues([$kept, $deleted]), $problems);

        self::assertSame($this->segmentIdsOf([$kept]), $this->emailSegmentIds($email));
        self::assertSame($this->segmentIdsOf([$kept]), $keptValues->segmentIds());
        self::assertSame(['The tag rule segment '.$deleted->getId().' no longer exists or is unpublished, so it was not added.'], $problems[ConnectorSettings::MARKER_OTHER]);
    }

    /**
     * Saved segment.
     *
     * @param string $name        Name
     * @param bool   $isPublished Whether it is published
     *
     * @return LeadList
     */
    private function segment(string $name, bool $isPublished = true): LeadList
    {
        $segment = new LeadList();
        $segment->setName($name);
        $segment->setAlias('rge-'.strtolower($name));
        $segment->setPublicName($name);
        $segment->setIsPublished($isPublished);
        $this->em->persist($segment);
        $this->em->flush();

        return $segment;
    }

    /**
     * Segment email with the given segments, not saved.
     *
     * @param list<LeadList> $segments Segments
     *
     * @return Email
     */
    private function segmentEmail(array $segments): Email
    {
        $email = new Email();
        $email->setEmailType('list');
        $email->setLists($segments);

        return $email;
    }

    /**
     * Rule values that give only the segments.
     *
     * @param list<LeadList> $segments Segments
     *
     * @return RuleValues
     */
    private function segmentValues(array $segments): RuleValues
    {
        return RuleValues::fromRow([RuleValues::SEGMENT_IDS => $this->segmentIdsOf($segments)]);
    }

    /**
     * Ids of the segments, in ascending order.
     *
     * @param list<LeadList> $segments Segments
     *
     * @return list<int>
     */
    private function segmentIdsOf(array $segments): array
    {
        return RuleValues::segmentIdList(array_map(static fn (LeadList $segment): ?int => $segment->getId(), $segments));
    }

    /**
     * Ids of the email's segments, in ascending order.
     *
     * @param Email $email Email
     *
     * @return list<int>
     */
    private function emailSegmentIds(Email $email): array
    {
        return $this->segmentIdsOf(array_values($email->getLists()->toArray()));
    }

    /**
     * Id of an email category deleted from Mautic, and a category that exists.
     *
     * @return array{int, Category}
     */
    private function deletedAndNewCategory(): array
    {
        $deleted   = $this->category('Old', 'email');
        $deletedId = (int) $deleted->getId();
        $new       = $this->category('New', 'email');
        $this->em->remove($deleted);
        $this->em->flush();

        return [$deletedId, $new];
    }

    /**
     * Saved category.
     *
     * @param string $title       Title
     * @param string $bundle      Bundle it is for
     * @param bool   $isPublished Whether it is published
     *
     * @return Category
     */
    private function category(string $title, string $bundle, bool $isPublished = true): Category
    {
        $category = new Category();
        $category->setTitle($title);
        $category->setAlias(strtolower($title).'-'.$bundle);
        $category->setBundle($bundle);
        $category->setIsPublished($isPublished);
        $this->em->persist($category);
        $this->em->flush();

        return $category;
    }

    /**
     * Email with the given settings, not saved.
     *
     * @param string|null   $fromName       From name
     * @param string|null   $fromAddress    From address
     * @param string|null   $replyToAddress Reply-To address
     * @param Category|null $category       Category
     *
     * @return Email
     */
    private function email(?string $fromName, ?string $fromAddress, ?string $replyToAddress, ?Category $category): Email
    {
        $email = new Email();
        $email->setFromName($fromName);
        $email->setFromAddress($fromAddress);
        $email->setReplyToAddress($replyToAddress);
        $email->setCategory($category);

        return $email;
    }

    /**
     * Rule values.
     *
     * @param string|null $fromName       From name
     * @param string|null $fromAddress    From address
     * @param string|null $replyToAddress Reply-To address
     * @param int|null    $categoryId     Category id
     *
     * @return RuleValues
     */
    private function values(?string $fromName, ?string $fromAddress, ?string $replyToAddress, ?int $categoryId): RuleValues
    {
        return RuleValues::fromRow([
            RuleValues::FROM_NAME        => $fromName,
            RuleValues::FROM_ADDRESS     => $fromAddress,
            RuleValues::REPLY_TO_ADDRESS => $replyToAddress,
            RuleValues::CATEGORY_ID      => $categoryId,
        ]);
    }

    /**
     * Empty problems by marker kind.
     *
     * @return array<string, list<string>>
     */
    private function problems(): array
    {
        return [ConnectorSettings::MARKER_UNSUBSCRIBE => [], ConnectorSettings::MARKER_IMAGES => [], ConnectorSettings::MARKER_OTHER => []];
    }
}
