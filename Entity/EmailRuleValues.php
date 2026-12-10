<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;

class EmailRuleValues
{
    public const TABLE = 'rge_studio_email_rule_values';

    private int $emailId = 0;

    private ?string $fromName = null;

    private ?string $fromAddress = null;

    private ?string $replyToAddress = null;

    private ?int $categoryId = null;

    private ?\DateTimeImmutable $dateModified = null;

    /**
     * Describe the table that keeps, per email, the settings the tag rules last wrote into it.
     *
     * The next export of the design replaces only these values, so a setting changed by hand in Mautic stays. The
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
        $builder->createField('fromName', Types::STRING)->columnName('from_name')->length(255)->nullable()->build();
        $builder->createField('fromAddress', Types::STRING)->columnName('from_address')->length(255)->nullable()->build();
        $builder->createField('replyToAddress', Types::STRING)->columnName('reply_to_address')->length(255)->nullable()->build();
        $builder->createField('categoryId', Types::INTEGER)->columnName('category_id')->nullable()->build();
        $builder->createField('dateModified', Types::DATETIME_IMMUTABLE)->columnName('date_modified')->nullable()->build();
    }

    /**
     * Id of the email the values were written into.
     *
     * @return int
     */
    public function getEmailId(): int
    {
        return $this->emailId;
    }

    /**
     * From name the tag rules wrote.
     *
     * @return string|null
     */
    public function getFromName(): ?string
    {
        return $this->fromName;
    }

    /**
     * From address the tag rules wrote.
     *
     * @return string|null
     */
    public function getFromAddress(): ?string
    {
        return $this->fromAddress;
    }

    /**
     * Reply-To address the tag rules wrote.
     *
     * @return string|null
     */
    public function getReplyToAddress(): ?string
    {
        return $this->replyToAddress;
    }

    /**
     * Category id the tag rules wrote.
     *
     * @return int|null
     */
    public function getCategoryId(): ?int
    {
        return $this->categoryId;
    }

    /**
     * When the values were last written, in UTC.
     *
     * @return \DateTimeImmutable|null
     */
    public function getDateModified(): ?\DateTimeImmutable
    {
        return $this->dateModified;
    }
}
