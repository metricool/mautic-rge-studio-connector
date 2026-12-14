<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Unit\Entity;

use Doctrine\ORM\Mapping\ClassMetadata;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRule;
use PHPUnit\Framework\TestCase;

final class TagRuleTest extends TestCase
{
    /**
     * The rules table has one row per tag and language, and room for the values a rule gives.
     *
     * @return void
     */
    public function testTableMapping(): void
    {
        $metadata = new ClassMetadata(TagRule::class);
        TagRule::loadMetadata($metadata);

        self::assertSame(TagRule::TABLE, $metadata->getTableName());
        self::assertSame(['rge_studio_tag_rule_unique' => ['columns' => ['tag', 'lang']]], $metadata->table['uniqueConstraints'] ?? null);
        self::assertSame(['id'], $metadata->getIdentifierFieldNames());
        self::assertSame('utf8mb4_bin', $metadata->getFieldMapping('tag')['options']['collation'] ?? null);

        $expected = [
            'tag'            => ['tag', 'string', 191, false],
            'language'       => ['lang', 'string', 32, false],
            'fromName'       => ['from_name', 'string', 255, true],
            'fromAddress'    => ['from_address', 'string', 255, true],
            'replyToAddress' => ['reply_to_address', 'string', 255, true],
            'categoryId'     => ['category_id', 'integer', null, true],
            'dateModified'   => ['date_modified', 'datetime_immutable', null, true],
            'modifiedBy'     => ['modified_by', 'string', 191, true],
        ];
        foreach ($expected as $field => [$column, $type, $length, $nullable]) {
            $mapping = $metadata->getFieldMapping($field);
            self::assertSame(
                [$column, $type, $length, $nullable],
                [$mapping['columnName'], $mapping['type'], $mapping['length'] ?? null, $mapping['nullable'] ?? false],
                $field
            );
        }
    }

    /**
     * A new rule is for no tag and any language, gives nothing and was never saved.
     *
     * @return void
     */
    public function testNewRuleIsEmpty(): void
    {
        $rule = new TagRule();

        self::assertNull($rule->getId());
        self::assertSame('', $rule->getTag());
        self::assertSame('', $rule->getLanguage());
        self::assertNull($rule->getFromName());
        self::assertNull($rule->getFromAddress());
        self::assertNull($rule->getReplyToAddress());
        self::assertNull($rule->getCategoryId());
        self::assertSame([], $rule->getSegmentIds());
        self::assertNull($rule->getDateModified());
        self::assertNull($rule->getModifiedBy());
        self::assertFalse($rule->hasSetting());
    }

    /**
     * Segment ids are kept once each, in ascending order, without ids that are not whole numbers above zero.
     *
     * @return void
     */
    public function testSegmentIdsAreCleaned(): void
    {
        $rule = new TagRule();
        $rule->setSegmentIds(['14', 3, 14, 0, 'x']);

        self::assertSame([3, 14], $rule->getSegmentIds());

        $rule->setSegmentIds([]);
        self::assertSame([], $rule->getSegmentIds());
        self::assertSame([], TagRule::fromRow([])->getSegmentIds());
    }

    /**
     * The tag is stored in lower case without spaces around it, and empty text counts as no value.
     *
     * @return void
     */
    public function testSettersClean(): void
    {
        $rule = new TagRule();
        $rule->setTag('  PR Team ');
        $rule->setLanguage(' es ');
        $rule->setFromName('  ');
        $rule->setFromAddress(' press@example.com ');
        $rule->setReplyToAddress(null);
        $rule->setCategoryId(7);

        self::assertSame('pr team', $rule->getTag());
        self::assertSame('es', $rule->getLanguage());
        self::assertNull($rule->getFromName());
        self::assertSame('press@example.com', $rule->getFromAddress());
        self::assertNull($rule->getReplyToAddress());
        self::assertSame(7, $rule->getCategoryId());

        $rule->setTag(null);
        $rule->setLanguage(null);
        self::assertSame('', $rule->getTag());
        self::assertSame('', $rule->getLanguage());

        $rule->setTag('PRÉNSA');
        self::assertSame('prénsa', $rule->getTag());
    }

    /**
     * A row without columns gives an empty rule.
     *
     * @return void
     */
    public function testFromEmptyRow(): void
    {
        $rule = TagRule::fromRow([]);

        self::assertNull($rule->getId());
        self::assertSame('', $rule->getTag());
        self::assertNull($rule->getFromName());
        self::assertNull($rule->getCategoryId());
        self::assertNull($rule->getDateModified());
    }

    /**
     * A rule has a setting as soon as any one value is given.
     *
     * @return void
     */
    public function testHasSettingForEachValue(): void
    {
        foreach (['setFromName' => 'Press', 'setFromAddress' => 'press@example.com', 'setReplyToAddress' => 'reply@example.com'] as $setter => $value) {
            $rule = new TagRule();
            $rule->{$setter}($value);
            self::assertTrue($rule->hasSetting(), $setter);
        }

        $rule = new TagRule();
        $rule->setCategoryId(3);
        self::assertTrue($rule->hasSetting());

        $rule = new TagRule();
        $rule->setSegmentIds([5]);
        self::assertTrue($rule->hasSetting());

        $rule->setSegmentIds([0]);
        self::assertFalse($rule->hasSetting());
    }

    /**
     * The label is the tag, with the language in brackets when the rule is limited to one.
     *
     * @return void
     */
    public function testLabel(): void
    {
        $rule = new TagRule();
        $rule->setTag('pr');
        self::assertSame('pr', $rule->label());

        $rule->setLanguage('pt_BR');
        self::assertSame('pr (pt_BR)', $rule->label());
    }

    /**
     * A row from the table becomes a rule, with its time read as UTC and wrong values left empty.
     *
     * @return void
     */
    public function testFromRow(): void
    {
        $rule = TagRule::fromRow([
            'id'               => '12',
            'tag'              => 'pr',
            'lang'             => 'es',
            'from_name'        => 'Prensa',
            'from_address'     => 'prensa@example.com',
            'reply_to_address' => 'reply@example.com',
            'category_id'      => '4',
            'date_modified'    => '2026-12-09 18:30:05',
            'modified_by'      => 'Admin User',
        ]);

        self::assertSame(12, $rule->getId());
        self::assertSame('pr', $rule->getTag());
        self::assertSame('es', $rule->getLanguage());
        self::assertSame('Prensa', $rule->getFromName());
        self::assertSame('prensa@example.com', $rule->getFromAddress());
        self::assertSame('reply@example.com', $rule->getReplyToAddress());
        self::assertSame(4, $rule->getCategoryId());
        self::assertSame('Admin User', $rule->getModifiedBy());
        self::assertSame('2026-12-09T18:30:05+00:00', $rule->getDateModified()?->format(\DATE_ATOM));

        $ruleFromBadRow = TagRule::fromRow(['id' => null, 'tag' => 5, 'category_id' => 'x', 'date_modified' => 'yesterday']);
        self::assertNull($ruleFromBadRow->getId());
        self::assertSame('', $ruleFromBadRow->getTag());
        self::assertSame('', $ruleFromBadRow->getLanguage());
        self::assertNull($ruleFromBadRow->getCategoryId());
        self::assertNull($ruleFromBadRow->getDateModified());
        self::assertNull($ruleFromBadRow->getModifiedBy());
    }
}
