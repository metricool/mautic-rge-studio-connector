<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;

class EmailRuleSegment
{
    public const TABLE = 'rge_studio_email_rule_segments';

    private int $emailId = 0;

    private int $segmentId = 0;

    /**
     * Describe the table of the segments the tag rules last wrote into each email, one row per email and segment.
     *
     * The next export of the design replaces only these segments, so segments changed by hand in Mautic stay. The
     * plugin reads and writes the table through DBAL. This mapping only lets Mautic create it.
     *
     * @param ORM\ClassMetadata<self> $metadata Doctrine metadata to fill
     *
     * @return void
     */
    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);
        $builder->setTable(self::TABLE);
        $builder->createField('emailId', Types::INTEGER)->columnName('email_id')->makePrimaryKey()->build();
        $builder->createField('segmentId', Types::INTEGER)->columnName('segment_id')->makePrimaryKey()->build();
    }

    /**
     * Id of the email the segment was written into.
     *
     * @return int
     */
    public function getEmailId(): int
    {
        return $this->emailId;
    }

    /**
     * Id of the Mautic segment the tag rules wrote.
     *
     * @return int
     */
    public function getSegmentId(): int
    {
        return $this->segmentId;
    }
}
