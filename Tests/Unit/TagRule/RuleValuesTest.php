<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Unit\TagRule;

use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRule;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\RuleValues;
use PHPUnit\Framework\TestCase;

final class RuleValuesTest extends TestCase
{
    /**
     * No values means null for every field and no rule labels.
     *
     * @return void
     */
    public function testNone(): void
    {
        $values = RuleValues::none();

        foreach (RuleValues::FIELDS as $field) {
            self::assertNull($values->value($field), $field);
        }
        self::assertSame([], $values->ruleLabels);
        self::assertSame(array_fill_keys(RuleValues::FIELDS, null), $values->toRow());
    }

    /**
     * Values from a row are trimmed, empty text is no value, and the category is a whole number above zero or the
     * deleted category mark, zero.
     *
     * @return void
     */
    public function testFromRowCleans(): void
    {
        $values = RuleValues::fromRow([
            RuleValues::FROM_NAME        => '  Press team ',
            RuleValues::FROM_ADDRESS     => '',
            RuleValues::REPLY_TO_ADDRESS => ['not text'],
            RuleValues::CATEGORY_ID      => '9',
            RuleValues::SEGMENT_IDS      => ['12', 3, 12],
            'other'                      => 'ignored',
        ], ['pr']);

        self::assertSame([
            RuleValues::FROM_NAME        => 'Press team',
            RuleValues::FROM_ADDRESS     => null,
            RuleValues::REPLY_TO_ADDRESS => null,
            RuleValues::CATEGORY_ID      => 9,
            RuleValues::SEGMENT_IDS      => '3,12',
        ], $values->toRow());
        self::assertSame(['pr'], $values->ruleLabels);

        self::assertSame(RuleValues::DELETED_CATEGORY_ID, RuleValues::fromRow([RuleValues::CATEGORY_ID => '0'])->value(RuleValues::CATEGORY_ID));
        self::assertNull(RuleValues::fromRow([RuleValues::CATEGORY_ID => '-1'])->value(RuleValues::CATEGORY_ID));
        self::assertNull(RuleValues::fromRow([RuleValues::CATEGORY_ID => 'x'])->value(RuleValues::CATEGORY_ID));
        self::assertSame(1, RuleValues::fromRow([RuleValues::CATEGORY_ID => 1])->value(RuleValues::CATEGORY_ID));
        self::assertSame('0', RuleValues::fromRow([RuleValues::FROM_NAME => 0])->value(RuleValues::FROM_NAME));
    }

    /**
     * A rule gives its four values and its label.
     *
     * @return void
     */
    public function testFromRule(): void
    {
        $rule = new TagRule();
        $rule->setTag('pr');
        $rule->setLanguage('es');
        $rule->setFromName('Prensa');
        $rule->setFromAddress('prensa@example.com');
        $rule->setReplyToAddress('reply@example.com');
        $rule->setCategoryId(4);
        $rule->setSegmentIds([7, 3]);

        $values = RuleValues::fromRule($rule);

        self::assertSame([
            RuleValues::FROM_NAME        => 'Prensa',
            RuleValues::FROM_ADDRESS     => 'prensa@example.com',
            RuleValues::REPLY_TO_ADDRESS => 'reply@example.com',
            RuleValues::CATEGORY_ID      => 4,
            RuleValues::SEGMENT_IDS      => '3,7',
        ], $values->toRow());
        self::assertSame([3, 7], $values->segmentIds());
        self::assertSame(['pr (es)'], $values->ruleLabels);
    }

    /**
     * Segment ids are read from ids joined by commas or from a list: whole numbers above zero only, once each, in
     * ascending order. The segments field stores them joined by commas, and no id is no value.
     *
     * @return void
     */
    public function testSegmentIds(): void
    {
        self::assertSame([1, 3, 20], RuleValues::segmentIdList(' 20, 3,x,-2,0,1.5,,3, 1 '));
        self::assertSame([2, 5, 7], RuleValues::segmentIdList([5, '2', ' 7 ', 2, 0, -1, 'a', null, ['9'], 3.5]));
        self::assertSame([8], RuleValues::segmentIdList(8));
        self::assertSame([], RuleValues::segmentIdList(null));
        self::assertSame([], RuleValues::segmentIdList(''));
        self::assertSame([], RuleValues::segmentIdList(new \stdClass()));

        self::assertSame('2,10', RuleValues::fromRow([RuleValues::SEGMENT_IDS => '10,2'])->value(RuleValues::SEGMENT_IDS));
        self::assertNull(RuleValues::fromRow([RuleValues::SEGMENT_IDS => []])->value(RuleValues::SEGMENT_IDS));
        self::assertNull(RuleValues::fromRow([RuleValues::SEGMENT_IDS => '-1'])->value(RuleValues::SEGMENT_IDS));
        self::assertSame([], RuleValues::none()->segmentIds());
        self::assertSame([4, 9], RuleValues::none()->with(RuleValues::SEGMENT_IDS, '9,4')->segmentIds());
    }

    /**
     * The stored segments keep the deleted segment mark, zero, which a list of segment ids never holds.
     *
     * @return void
     */
    public function testStoredSegmentsKeepTheDeletedSegmentMark(): void
    {
        $values = RuleValues::fromRow([RuleValues::SEGMENT_IDS => [7, RuleValues::DELETED_SEGMENT_ID]]);

        self::assertSame('0,7', $values->value(RuleValues::SEGMENT_IDS));
        self::assertSame([RuleValues::DELETED_SEGMENT_ID, 7], $values->segmentIds());
        self::assertSame('0', RuleValues::fromRow([RuleValues::SEGMENT_IDS => '0'])->value(RuleValues::SEGMENT_IDS));
        self::assertSame([7], RuleValues::segmentIdList($values->value(RuleValues::SEGMENT_IDS)));
    }

    /**
     * Changing one field leaves the others and the labels alone, and the original unchanged.
     *
     * @return void
     */
    public function testWith(): void
    {
        $values  = RuleValues::fromRow([RuleValues::FROM_NAME => 'Press'], ['pr']);
        $newValues = $values->with(RuleValues::CATEGORY_ID, '3')->with(RuleValues::FROM_NAME, ' ');

        self::assertSame('Press', $values->value(RuleValues::FROM_NAME));
        self::assertNull($values->value(RuleValues::CATEGORY_ID));
        self::assertNull($newValues->value(RuleValues::FROM_NAME));
        self::assertSame(3, $newValues->value(RuleValues::CATEGORY_ID));
        self::assertSame(['pr'], $newValues->ruleLabels);
    }
}
