<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\TagRule;

use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRule;

final class RuleValues
{
    public const FROM_NAME        = 'from_name';
    public const FROM_ADDRESS     = 'from_address';
    public const REPLY_TO_ADDRESS = 'reply_to_address';
    public const CATEGORY_ID      = 'category_id';
    public const SEGMENT_IDS      = 'segment_ids';

    public const FIELDS = [self::FROM_NAME, self::FROM_ADDRESS, self::REPLY_TO_ADDRESS, self::CATEGORY_ID, self::SEGMENT_IDS];

    /**
     * Category id kept as the rules' last write when the category they wrote was deleted while the email's category was
     * set or emptied by hand. It matches no category and no empty category, so the hand category stays.
     */
    public const DELETED_CATEGORY_ID = 0;

    /**
     * Build the values.
     *
     * @param array<string, string|int|null> $values     Value per field, keyed by the FIELDS constants
     * @param list<string>                   $ruleLabels Labels of the tag rules the values came from
     */
    private function __construct(private array $values, public readonly array $ruleLabels)
    {
    }

    /**
     * No value for any field.
     *
     * @return self
     */
    public static function none(): self
    {
        return new self([], []);
    }

    /**
     * Values one tag rule gives.
     *
     * @param TagRule $rule Tag rule
     *
     * @return self
     */
    public static function fromRule(TagRule $rule): self
    {
        return self::fromRow([
            self::FROM_NAME        => $rule->getFromName(),
            self::FROM_ADDRESS     => $rule->getFromAddress(),
            self::REPLY_TO_ADDRESS => $rule->getReplyToAddress(),
            self::CATEGORY_ID      => $rule->getCategoryId(),
            self::SEGMENT_IDS      => $rule->getSegmentIds(),
        ], [$rule->label()]);
    }

    /**
     * Segment ids a value of the segments field holds: the whole numbers above zero, once each, in ascending order.
     *
     * @param mixed $value Ids joined by commas, or a list of ids
     *
     * @return list<int>
     */
    public static function segmentIdList(mixed $value): array
    {
        $parts = is_array($value) ? $value : explode(',', is_scalar($value) ? (string) $value : '');
        $ids   = [];
        foreach ($parts as $part) {
            $text = is_scalar($part) ? trim((string) $part) : '';
            $id   = (int) $text;
            if (1 === preg_match('/^\d+$/', $text) && $id > 0) {
                $ids[$id] = $id;
            }
        }
        ksort($ids);

        return array_values($ids);
    }

    /**
     * Values read from a row whose columns are named like the FIELDS constants.
     *
     * @param array<string, mixed> $row        Row to read
     * @param list<string>         $ruleLabels Labels of the tag rules the values came from
     *
     * @return self
     */
    public static function fromRow(array $row, array $ruleLabels = []): self
    {
        $values = [];
        foreach (self::FIELDS as $field) {
            $values[$field] = self::clean($field, $row[$field] ?? null);
        }

        return new self($values, $ruleLabels);
    }

    /**
     * Value of one field, null when there is none.
     *
     * @param string $field One of the FIELDS constants
     *
     * @return string|int|null
     */
    public function value(string $field): string|int|null
    {
        return $this->values[$field] ?? null;
    }

    /**
     * Segment ids of the segments field, in ascending order, none when it has no value.
     *
     * @return list<int>
     */
    public function segmentIds(): array
    {
        return self::segmentIdList($this->value(self::SEGMENT_IDS));
    }

    /**
     * The same values with one field changed.
     *
     * @param string          $field One of the FIELDS constants
     * @param string|int|null $value New value, null for none
     *
     * @return self
     */
    public function with(string $field, string|int|null $value): self
    {
        $values         = $this->values;
        $values[$field] = self::clean($field, $value);

        return new self($values, $this->ruleLabels);
    }

    /**
     * Value of every field, keyed by the FIELDS constants.
     *
     * @return array<string, string|int|null>
     */
    public function toRow(): array
    {
        $row = [];
        foreach (self::FIELDS as $field) {
            $row[$field] = $this->value($field);
        }

        return $row;
    }

    /**
     * Value as stored: a whole number for the category, DELETED_CATEGORY_ID included, the segment ids in ascending order
     * joined by commas, trimmed text for the others, null when empty.
     *
     * @param string $field Field the value is for
     * @param mixed  $value Value to clean
     *
     * @return string|int|null
     */
    private static function clean(string $field, mixed $value): string|int|null
    {
        if (self::CATEGORY_ID === $field) {
            return is_numeric($value) && $value >= self::DELETED_CATEGORY_ID ? (int) $value : null;
        }

        if (self::SEGMENT_IDS === $field) {
            $segmentIds = self::segmentIdList($value);

            return [] === $segmentIds ? null : implode(',', $segmentIds);
        }

        $text = is_scalar($value) ? trim((string) $value) : '';

        return '' === $text ? null : $text;
    }
}
