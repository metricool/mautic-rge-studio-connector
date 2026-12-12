<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\TagRule;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CategoryBundle\Entity\Category;
use Mautic\EmailBundle\Entity\Email;
use MauticPlugin\RgeStudioConnectorBundle\Settings\ConnectorSettings;

class RuleValuesWriter
{
    private const EMAIL_COLUMN_LIMIT = 191;

    /**
     * Build the writer.
     *
     * @param EntityManagerInterface $entityManager Entity manager that loads categories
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
     * every later export too.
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
            $emailValue    = $this->emailValue($email, $field);
            $ruleValue     = $ruleValues->value($field);
            $previousValue = $previousValues->value($field);
            $existingValue = $this->existingValue($field, $previousValue);
            $ownedValue    = $isEmailSavedSinceLastWrite ? $previousValue : $existingValue;
            if ($emailValue !== $ownedValue && (null === $emailValue || $emailValue !== $ruleValue)) {
                $keptValues = $keptValues->with($field, null === $existingValue && null !== $previousValue ? RuleValues::DELETED_CATEGORY_ID : $previousValue);
                continue;
            }

            $keptValues = $keptValues->with($field, $this->setEmailValue($email, $field, $ruleValue, $problems));
        }

        return $keptValues;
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
