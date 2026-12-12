<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Functional\TagRule;

use Mautic\CategoryBundle\Entity\Category;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Email;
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
