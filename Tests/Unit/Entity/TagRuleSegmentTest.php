<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Unit\Entity;

use Doctrine\ORM\Mapping\ClassMetadata;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRuleSegment;
use PHPUnit\Framework\TestCase;

final class TagRuleSegmentTest extends TestCase
{
    /**
     * The table keeps one row per rule and segment, keyed by both ids.
     *
     * @return void
     */
    public function testTableMapping(): void
    {
        $metadata = new ClassMetadata(TagRuleSegment::class);
        TagRuleSegment::loadMetadata($metadata);

        self::assertSame(TagRuleSegment::TABLE, $metadata->getTableName());
        self::assertSame(['ruleId', 'segmentId'], $metadata->getIdentifierFieldNames());
        self::assertTrue($metadata->isIdentifierNatural());
        self::assertSame(['rule_id', 'integer', false], $this->column($metadata, 'ruleId'));
        self::assertSame(['segment_id', 'integer', false], $this->column($metadata, 'segmentId'));
    }

    /**
     * A new row is for no rule and no segment.
     *
     * @return void
     */
    public function testNewRowIsEmpty(): void
    {
        $row = new TagRuleSegment();

        self::assertSame(0, $row->getRuleId());
        self::assertSame(0, $row->getSegmentId());
    }

    /**
     * Column name, type and whether it may be empty, of one field.
     *
     * @param ClassMetadata<TagRuleSegment> $metadata Table mapping
     * @param string                        $field    Field name
     *
     * @return array{mixed, mixed, mixed}
     */
    private function column(ClassMetadata $metadata, string $field): array
    {
        $mapping = $metadata->getFieldMapping($field);

        return [$mapping['columnName'], $mapping['type'], $mapping['nullable'] ?? false];
    }
}
