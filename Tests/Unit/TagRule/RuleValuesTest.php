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
            'other'                      => 'ignored',
        ], ['pr']);

        self::assertSame([
            RuleValues::FROM_NAME        => 'Press team',
            RuleValues::FROM_ADDRESS     => null,
            RuleValues::REPLY_TO_ADDRESS => null,
            RuleValues::CATEGORY_ID      => 9,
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

        $values = RuleValues::fromRule($rule);

        self::assertSame([
            RuleValues::FROM_NAME        => 'Prensa',
            RuleValues::FROM_ADDRESS     => 'prensa@example.com',
            RuleValues::REPLY_TO_ADDRESS => 'reply@example.com',
            RuleValues::CATEGORY_ID      => 4,
        ], $values->toRow());
        self::assertSame(['pr (es)'], $values->ruleLabels);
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
