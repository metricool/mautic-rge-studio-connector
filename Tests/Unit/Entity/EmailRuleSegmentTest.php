<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Unit\Entity;

use Doctrine\ORM\Mapping\ClassMetadata;
use MauticPlugin\RgeStudioConnectorBundle\Entity\EmailRuleSegment;
use PHPUnit\Framework\TestCase;

final class EmailRuleSegmentTest extends TestCase
{
    /**
     * The table keeps one row per email and segment the rules wrote, keyed by both ids.
     *
     * @return void
     */
    public function testTableMapping(): void
    {
        $metadata = new ClassMetadata(EmailRuleSegment::class);
        EmailRuleSegment::loadMetadata($metadata);

        self::assertSame(EmailRuleSegment::TABLE, $metadata->getTableName());
        self::assertSame(['emailId', 'segmentId'], $metadata->getIdentifierFieldNames());
        self::assertTrue($metadata->isIdentifierNatural());
        self::assertSame(['email_id', 'integer', false], $this->column($metadata, 'emailId'));
        self::assertSame(['segment_id', 'integer', false], $this->column($metadata, 'segmentId'));
    }

    /**
     * A new row is for no email and no segment.
     *
     * @return void
     */
    public function testNewRowIsEmpty(): void
    {
        $row = new EmailRuleSegment();

        self::assertSame(0, $row->getEmailId());
        self::assertSame(0, $row->getSegmentId());
    }

    /**
     * Column name, type and whether it may be empty, of one field.
     *
     * @param ClassMetadata<EmailRuleSegment> $metadata Table mapping
     * @param string                          $field    Field name
     *
     * @return array{mixed, mixed, mixed}
     */
    private function column(ClassMetadata $metadata, string $field): array
    {
        $mapping = $metadata->getFieldMapping($field);

        return [$mapping['columnName'], $mapping['type'], $mapping['nullable'] ?? false];
    }
}
