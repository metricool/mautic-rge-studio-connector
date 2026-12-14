<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\TagRule;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CategoryBundle\Entity\Category;
use Mautic\EmailBundle\Entity\Email;
use Mautic\LeadBundle\Entity\LeadList;
use MauticPlugin\RgeStudioConnectorBundle\Import\EmailImporter;
use MauticPlugin\RgeStudioConnectorBundle\Settings\ConnectorSettings;

class RuleValuesWriter
{
    private const EMAIL_COLUMN_LIMIT = 191;

    /**
     * Build the writer.
     *
     * @param EntityManagerInterface $entityManager Entity manager that loads categories and segments
     */
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * Write the tag rule settings into an email and tell what to keep as the rules' last writes.
     *
     * A setting is written when it still holds what the rules wrote last time, empty when they wrote nothing. A
     * setting the rules gave before and no longer give is emptied. A setting changed by hand in Mautic, emptied
     * included, stays, and the rules' earlier value is kept for it, so the hand change keeps winning on every later
     * export, with or without a matching rule. A hand value equal to the new rule value becomes the rules' again.
     * Deleting a category empties it on every email that had it without saving the emails, so a category the rules
     * wrote that no longer exists counts as theirs while the email was not saved since, and the rules write it again.
     * When the email's category stays by hand instead, RuleValues::DELETED_CATEGORY_ID is kept for it, so it stays on
     * every later export too. The segments follow the same rules as one setting, see writeSegments().
     *
     * @param Email                       $email                      Email being saved
     * @param RuleValues                  $ruleValues                 Settings the tag rules give now
     * @param RuleValues                  $previousValues             Settings the tag rules wrote into this email last time
     * @param array<string, list<string>> $problems                   Problems by marker kind, added to
     * @param bool                        $isEmailSavedSinceLastWrite Whether the email was saved after the rules last wrote into it, so a change may be by hand
     *
     * @return RuleValues Settings to keep as the rules' last writes for this email
     */
    public function write(Email $email, RuleValues $ruleValues, RuleValues $previousValues, array &$problems, bool $isEmailSavedSinceLastWrite = true): RuleValues
    {
        $keptValues = RuleValues::none();
        foreach (RuleValues::FIELDS as $field) {
            $keptValue = RuleValues::SEGMENT_IDS === $field
                ? $this->writeSegments($email, $ruleValues, $previousValues, $problems, $isEmailSavedSinceLastWrite)
                : $this->writeValue($email, $field, $ruleValues, $previousValues, $problems, $isEmailSavedSinceLastWrite);
            $keptValues = $keptValues->with($field, $keptValue);
        }

        return $keptValues;
    }

    /**
     * Write one setting other than the segments, as write() describes, and return the value to keep as the rules' last
     * write.
     *
     * @param Email                       $email                      Email being saved
     * @param string                      $field                      One of the RuleValues::FIELDS constants, not the segments
     * @param RuleValues                  $ruleValues                 Settings the tag rules give now
     * @param RuleValues                  $previousValues             Settings the tag rules wrote into this email last time
     * @param array<string, list<string>> $problems                   Problems by marker kind, added to
     * @param bool                        $isEmailSavedSinceLastWrite Whether the email was saved after the rules last wrote into it
     *
     * @return string|int|null
     */
    private function writeValue(Email $email, string $field, RuleValues $ruleValues, RuleValues $previousValues, array &$problems, bool $isEmailSavedSinceLastWrite): string|int|null
    {
        $emailValue    = $this->emailValue($email, $field);
        $ruleValue     = $ruleValues->value($field);
        $previousValue = $previousValues->value($field);
        $existingValue = $this->existingValue($field, $previousValue);
        $ownedValue    = $isEmailSavedSinceLastWrite ? $previousValue : $existingValue;
        if ($emailValue !== $ownedValue && (null === $emailValue || $emailValue !== $ruleValue)) {
            return null === $existingValue && null !== $previousValue ? RuleValues::DELETED_CATEGORY_ID : $previousValue;
        }

        return $this->setEmailValue($email, $field, $ruleValue, $problems);
    }

    /**
     * Write the segments the tag rules give into a segment email and return the segment ids to keep as the rules' last
     * write, joined by commas.
     *
     * The segments count as one setting. They are the rules' when they are the segments the rules wrote last time, none
     * when the rules wrote none, and they are then replaced with the segments the rules give now. Segments changed by
     * hand in Mautic, emptied included, stay, and the rules' earlier segments are kept for them. Segments equal to the
     * ones the rules give now become the rules' again. Deleting a segment removes it from its emails without saving
     * them, so while the email was not saved since the rules last wrote into it, a deleted segment counts on neither
     * side and is no hand change. Once the email was saved, the rules' earlier segments are compared as they were
     * written, so segments set or emptied by hand stay, and when one of the rules' segments was deleted,
     * RuleValues::DELETED_SEGMENT_ID is kept with them, so they stay on every later export too. A segment the rules give
     * that no longer exists or is unpublished is not added and is reported. A campaign email gets no segments, as Mautic
     * removes them when it saves one, so the rules keep none for it.
     *
     * @param Email                       $email                      Email being saved
     * @param RuleValues                  $ruleValues                 Settings the tag rules give now
     * @param RuleValues                  $previousValues             Settings the tag rules wrote into this email last time
     * @param array<string, list<string>> $problems                   Problems by marker kind, added to
     * @param bool                        $isEmailSavedSinceLastWrite Whether the email was saved after the rules last wrote into it
     *
     * @return string
     */
    private function writeSegments(Email $email, RuleValues $ruleValues, RuleValues $previousValues, array &$problems, bool $isEmailSavedSinceLastWrite): string
    {
        if (EmailImporter::SEGMENT_EMAIL !== $email->getEmailType()) {
            return '';
        }

        $previousSegmentIds = $previousValues->segmentIds();
        $existingSegmentIds = $this->existingSegmentIds($previousSegmentIds);
        $ownedSegmentIds    = $isEmailSavedSinceLastWrite ? $previousSegmentIds : $existingSegmentIds;
        $emailSegmentIds    = $this->segmentIds($this->existingSegments($email->getLists()));
        $ruleSegments       = $this->publishedSegments($this->existingSegments($this->segmentsById($ruleValues->segmentIds())));
        $ruleSegmentIds     = $this->segmentIds($ruleSegments);
        if ($emailSegmentIds !== $ownedSegmentIds && ([] === $emailSegmentIds || $emailSegmentIds !== $ruleSegmentIds)) {
            return implode(',', $existingSegmentIds === $previousSegmentIds ? $previousSegmentIds : [RuleValues::DELETED_SEGMENT_ID, ...$existingSegmentIds]);
        }

        foreach (array_diff($ruleValues->segmentIds(), $ruleSegmentIds) as $segmentId) {
            $problems[ConnectorSettings::MARKER_OTHER][] = 'The tag rule segment '.$segmentId.' no longer exists or is unpublished, so it was not added.';
        }
        $email->setLists($ruleSegments);

        return implode(',', $ruleSegmentIds);
    }

    /**
     * The segment ids the rules wrote that still exist, in ascending order: DELETED_SEGMENT_ID, and the ids of segments
     * that were not deleted.
     *
     * @param list<int> $segmentIds Segment ids the rules wrote, in ascending order
     *
     * @return list<int>
     */
    private function existingSegmentIds(array $segmentIds): array
    {
        $deletedMarkerIds = in_array(RuleValues::DELETED_SEGMENT_ID, $segmentIds, true) ? [RuleValues::DELETED_SEGMENT_ID] : [];

        return [...$deletedMarkerIds, ...$this->segmentIds($this->existingSegments($this->segmentsById($segmentIds)))];
    }

    /**
     * Segments loaded by id, leaving out ids no segment has.
     *
     * @param list<int> $segmentIds Segment ids
     *
     * @return list<LeadList>
     */
    private function segmentsById(array $segmentIds): array
    {
        $segments = [];
        foreach ($segmentIds as $segmentId) {
            $segment = $this->entityManager->find(LeadList::class, $segmentId);
            if ($segment instanceof LeadList) {
                $segments[] = $segment;
            }
        }

        return $segments;
    }

    /**
     * The segments that still exist: on Mautic 7, a deleted segment can stay in the database with a deletion date.
     *
     * @param iterable<mixed> $segments Segments
     *
     * @return list<LeadList>
     */
    private function existingSegments(iterable $segments): array
    {
        $existingSegments = [];
        foreach ($segments as $segment) {
            if ($segment instanceof LeadList && !self::isSoftDeleted($segment)) {
                $existingSegments[] = $segment;
            }
        }

        return $existingSegments;
    }

    /**
     * The published segments.
     *
     * @param list<LeadList> $segments Segments
     *
     * @return list<LeadList>
     */
    private function publishedSegments(array $segments): array
    {
        $publishedSegments = [];
        foreach ($segments as $segment) {
            if ($segment->getIsPublished()) {
                $publishedSegments[] = $segment;
            }
        }

        return $publishedSegments;
    }

    /**
     * Ids of the segments, in ascending order.
     *
     * @param list<LeadList> $segments Segments
     *
     * @return list<int>
     */
    private function segmentIds(array $segments): array
    {
        return RuleValues::segmentIdList(array_map(static fn (LeadList $segment): ?int => $segment->getId(), $segments));
    }

    /**
     * Whether the segment was deleted but stays in the database with a deletion date, which only Mautic 7 does.
     *
     * @param LeadList $segment Segment
     *
     * @return bool
     */
    private static function isSoftDeleted(LeadList $segment): bool
    {
        return (new \ReflectionClass(LeadList::class))->hasMethod('isDeleted') && $segment->isDeleted();
    }

    /**
     * Value of one setting as the email can still hold it: null for a category that no longer exists, the value itself
     * otherwise, RuleValues::DELETED_CATEGORY_ID included.
     *
     * @param string          $field One of the RuleValues::FIELDS constants
     * @param string|int|null $value Value the rules wrote last time
     *
     * @return string|int|null
     */
    private function existingValue(string $field, string|int|null $value): string|int|null
    {
        if (RuleValues::CATEGORY_ID === $field && RuleValues::DELETED_CATEGORY_ID !== $value && null !== $value && null === $this->entityManager->find(Category::class, (int) $value)) {
            return null;
        }

        return $value;
    }

    /**
     * Current value of one setting of the email, cleaned like rule values.
     *
     * @param Email  $email Email
     * @param string $field One of the RuleValues::FIELDS constants
     *
     * @return string|int|null
     */
    private function emailValue(Email $email, string $field): string|int|null
    {
        $value = match ($field) {
            RuleValues::FROM_NAME        => $email->getFromName(),
            RuleValues::FROM_ADDRESS     => $email->getFromAddress(),
            RuleValues::REPLY_TO_ADDRESS => $email->getReplyToAddress(),
            default                      => $email->getCategory()?->getId(),
        };

        return RuleValues::none()->with($field, is_scalar($value) ? $value : null)->value($field);
    }

    /**
     * Set one setting of the email and return the value it now has.
     *
     * A category that no longer exists, is unpublished or is not for emails is not set and is reported, and so is a text
     * longer than the email column, from a rule saved before rules were limited to it.
     *
     * @param Email                       $email    Email
     * @param string                      $field    One of the RuleValues::FIELDS constants
     * @param string|int|null             $value    Value to set, null to empty the setting
     * @param array<string, list<string>> $problems Problems by marker kind, added to
     *
     * @return string|int|null
     */
    private function setEmailValue(Email $email, string $field, string|int|null $value, array &$problems): string|int|null
    {
        if (RuleValues::CATEGORY_ID === $field) {
            return $this->setCategory($email, $value, $problems);
        }

        $text = null === $value ? null : (string) $value;
        if (null !== $text && mb_strlen($text) > self::EMAIL_COLUMN_LIMIT) {
            $problems[ConnectorSettings::MARKER_OTHER][] = 'The tag rule '.TagRuleMatcher::FIELD_NAMES[$field].' has more than the '.self::EMAIL_COLUMN_LIMIT.' characters an email takes, so it was not set.';
            $text = null;
        }
        match ($field) {
            RuleValues::FROM_NAME    => $email->setFromName($text),
            RuleValues::FROM_ADDRESS => $email->setFromAddress($text),
            default                  => $email->setReplyToAddress($text),
        };

        return $text;
    }

    /**
     * Set the email's category from its id and return the id it now has.
     *
     * @param Email                       $email      Email
     * @param string|int|null             $categoryId Category id, null for none
     * @param array<string, list<string>> $problems   Problems by marker kind, added to
     *
     * @return int|null
     */
    private function setCategory(Email $email, string|int|null $categoryId, array &$problems): ?int
    {
        $category = null === $categoryId ? null : $this->entityManager->find(Category::class, (int) $categoryId);
        if (null !== $categoryId && !$this->isEmailCategory($category)) {
            $problems[ConnectorSettings::MARKER_OTHER][] = 'The tag rule category '.$categoryId.' no longer exists, is unpublished or is not for emails, so the category was not set.';
            $category = null;
        }

        $email->setCategory($category);

        return $category?->getId();
    }

    /**
     * Whether the category exists, is published and is offered for emails.
     *
     * @param Category|null $category Category loaded by id
     *
     * @return bool
     */
    private function isEmailCategory(?Category $category): bool
    {
        return $category instanceof Category && $category->getIsPublished() && in_array($category->getBundle(), ['email', 'global'], true);
    }
}
