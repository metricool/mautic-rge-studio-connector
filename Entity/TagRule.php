<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\RuleValues;

class TagRule
{
    public const TABLE = 'rge_studio_tag_rules';

    private ?int $id = null;

    private string $tag = '';

    private string $language = '';

    private ?string $fromName = null;

    private ?string $fromAddress = null;

    private ?string $replyToAddress = null;

    private ?int $categoryId = null;

    /**
     * @var list<int>
     */
    private array $segmentIds = [];

    private ?\DateTimeImmutable $dateModified = null;

    private ?string $modifiedBy = null;

    /**
     * Describe the table of tag rules: the email settings an export gets for one design tag, in one language or in any.
     *
     * The tag column compares exactly, accents included, so prensa and prénsa are two tags as in the matching. The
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
        $builder->addUniqueConstraint(['tag', 'lang'], 'rge_studio_tag_rule_unique');
        $builder->addId();
        $builder->createField('tag', Types::STRING)->columnName('tag')->length(191)->option('collation', 'utf8mb4_bin')->build();
        $builder->createField('language', Types::STRING)->columnName('lang')->length(32)->build();
        $builder->createField('fromName', Types::STRING)->columnName('from_name')->length(255)->nullable()->build();
        $builder->createField('fromAddress', Types::STRING)->columnName('from_address')->length(255)->nullable()->build();
        $builder->createField('replyToAddress', Types::STRING)->columnName('reply_to_address')->length(255)->nullable()->build();
        $builder->createField('categoryId', Types::INTEGER)->columnName('category_id')->nullable()->build();
        $builder->createField('dateModified', Types::DATETIME_IMMUTABLE)->columnName('date_modified')->nullable()->build();
        $builder->createField('modifiedBy', Types::STRING)->columnName('modified_by')->length(191)->nullable()->build();
    }

    /**
     * Rule built from a row of its table.
     *
     * @param array<string, mixed> $row Row with every column of the table
     *
     * @return self
     */
    public static function fromRow(array $row): self
    {
        $row += array_fill_keys(['id', 'tag', 'lang', 'from_name', 'from_address', 'reply_to_address', 'category_id', 'date_modified', 'modified_by'], null);

        $rule                 = new self();
        $rule->id             = self::number($row['id']);
        $rule->tag            = (string) self::text($row['tag']);
        $rule->language       = (string) self::text($row['lang']);
        $rule->fromName       = self::text($row['from_name']);
        $rule->fromAddress    = self::text($row['from_address']);
        $rule->replyToAddress = self::text($row['reply_to_address']);
        $rule->categoryId     = self::number($row['category_id']);
        $rule->modifiedBy     = self::text($row['modified_by']);
        $rule->dateModified   = self::date($row['date_modified']);

        return $rule;
    }

    /**
     * Row id, null for a rule not saved yet.
     *
     * @return int|null
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Design tag the rule is for, in lower case.
     *
     * @return string
     */
    public function getTag(): string
    {
        return $this->tag;
    }

    /**
     * Set the design tag, stored in lower case without spaces around it.
     *
     * @param string|null $tag Design tag
     *
     * @return void
     */
    public function setTag(?string $tag): void
    {
        $this->tag = mb_strtolower(trim((string) $tag));
    }

    /**
     * Mautic language code the rule is limited to, empty for any language.
     *
     * @return string
     */
    public function getLanguage(): string
    {
        return $this->language;
    }

    /**
     * Set the language the rule is limited to, empty for any language.
     *
     * @param string|null $language Mautic language code
     *
     * @return void
     */
    public function setLanguage(?string $language): void
    {
        $this->language = trim((string) $language);
    }

    /**
     * From name the rule gives.
     *
     * @return string|null
     */
    public function getFromName(): ?string
    {
        return $this->fromName;
    }

    /**
     * Set the From name, empty for none.
     *
     * @param string|null $fromName From name
     *
     * @return void
     */
    public function setFromName(?string $fromName): void
    {
        $this->fromName = self::text($fromName);
    }

    /**
     * From address the rule gives.
     *
     * @return string|null
     */
    public function getFromAddress(): ?string
    {
        return $this->fromAddress;
    }

    /**
     * Set the From address, empty for none.
     *
     * @param string|null $fromAddress From address
     *
     * @return void
     */
    public function setFromAddress(?string $fromAddress): void
    {
        $this->fromAddress = self::text($fromAddress);
    }

    /**
     * Reply-To address the rule gives.
     *
     * @return string|null
     */
    public function getReplyToAddress(): ?string
    {
        return $this->replyToAddress;
    }

    /**
     * Set the Reply-To address, empty for none.
     *
     * @param string|null $replyToAddress Reply-To address
     *
     * @return void
     */
    public function setReplyToAddress(?string $replyToAddress): void
    {
        $this->replyToAddress = self::text($replyToAddress);
    }

    /**
     * Id of the Mautic category the rule gives.
     *
     * @return int|null
     */
    public function getCategoryId(): ?int
    {
        return $this->categoryId;
    }

    /**
     * Set the category id, null for none.
     *
     * @param int|null $categoryId Mautic category id
     *
     * @return void
     */
    public function setCategoryId(?int $categoryId): void
    {
        $this->categoryId = $categoryId;
    }

    /**
     * Ids of the Mautic segments the rule gives, in ascending order. They are kept in their own table.
     *
     * @return list<int>
     */
    public function getSegmentIds(): array
    {
        return $this->segmentIds;
    }

    /**
     * Set the segment ids, none for no segment. Ids that are not whole numbers above zero are dropped, and each id is
     * kept once.
     *
     * @param array<mixed> $segmentIds Mautic segment ids
     *
     * @return void
     */
    public function setSegmentIds(array $segmentIds): void
    {
        $this->segmentIds = RuleValues::segmentIdList($segmentIds);
    }

    /**
     * When the rule was last saved, in UTC.
     *
     * @return \DateTimeImmutable|null
     */
    public function getDateModified(): ?\DateTimeImmutable
    {
        return $this->dateModified;
    }

    /**
     * Name of the Mautic user who last saved the rule.
     *
     * @return string|null
     */
    public function getModifiedBy(): ?string
    {
        return $this->modifiedBy;
    }

    /**
     * Whether the rule gives at least one email setting.
     *
     * @return bool
     */
    public function hasSetting(): bool
    {
        return null !== $this->fromName || null !== $this->fromAddress || null !== $this->replyToAddress || null !== $this->categoryId || [] !== $this->segmentIds;
    }

    /**
     * Name shown for the rule: the tag, with the language in brackets when the rule is limited to one.
     *
     * @return string
     */
    public function label(): string
    {
        return '' === $this->language ? $this->tag : $this->tag.' ('.$this->language.')';
    }

    /**
     * Whole number from a column, null when it is empty.
     *
     * @param mixed $value Column value
     *
     * @return int|null
     */
    private static function number(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * Time from a column stored in UTC, null when it is empty or not a time.
     *
     * @param mixed $value Column value
     *
     * @return \DateTimeImmutable|null
     */
    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value)) {
            return null;
        }

        return \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value, new \DateTimeZone('UTC')) ?: null;
    }

    /**
     * Trimmed text, null when empty or not a string.
     *
     * @param mixed $value Value to read
     *
     * @return string|null
     */
    private static function text(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return '' === $value ? null : $value;
    }
}
