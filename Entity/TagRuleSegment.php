<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;

class TagRuleSegment
{
    public const TABLE = 'rge_studio_tag_rule_segments';

    private int $ruleId = 0;

    private int $segmentId = 0;

    /**
     * Describe the table of the segments each tag rule gives, one row per rule and segment.
     *
     * The plugin reads and writes the table through DBAL. This mapping only lets Mautic create it.
     *
     * @param ORM\ClassMetadata<self> $metadata Doctrine metadata to fill
     *
     * @return void
     */
    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);
        $builder->setTable(self::TABLE);
        $builder->createField('ruleId', Types::INTEGER)->columnName('rule_id')->makePrimaryKey()->build();
        $builder->createField('segmentId', Types::INTEGER)->columnName('segment_id')->makePrimaryKey()->build();
    }

    /**
     * Id of the tag rule that gives the segment.
     *
     * @return int
     */
    public function getRuleId(): int
    {
        return $this->ruleId;
    }

    /**
     * Id of the Mautic segment the rule gives.
     *
     * @return int
     */
    public function getSegmentId(): int
    {
        return $this->segmentId;
    }
}
