<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\TagRule;

use Mautic\EmailBundle\Entity\Email;
use MauticPlugin\RgeStudioConnectorBundle\Import\ConnectorConfigurationException;
use MauticPlugin\RgeStudioConnectorBundle\Import\DesignLanguageReader;
use MauticPlugin\RgeStudioConnectorBundle\Payload\DesignExport;

class EmailSettingsFiller
{
    /**
     * Build the filler.
     *
     * @param DesignLanguageReader $languages Reads the design language
     * @param TagRuleMatcher       $matcher   Finds the settings the tag rules give
     * @param RuleValuesWriter     $writer    Writes those settings into the email
     * @param TagRuleStore         $store     Tag rule tables
     */
    public function __construct(
        private DesignLanguageReader $languages,
        private TagRuleMatcher $matcher,
        private RuleValuesWriter $writer,
        private TagRuleStore $store,
    ) {
    }

    /**
     * Check that the tag rule tables exist.
     *
     * @return void
     *
     * @throws ConnectorConfigurationException When a table is missing
     */
    public function checkTables(): void
    {
        $this->store->checkTables();
    }

    /**
     * Set the email language from the design and fill the settings the design's tag rules give.
     *
     * @param Email                       $email    Email being saved
     * @param DesignExport                $export   Export being imported
     * @param array<string, list<string>> $problems Problems by marker kind, added to
     *
     * @return RuleValues|null Settings the rules own in the email, with the labels of the rules applied, or null when
     *                         the rule tables are missing
     */
    public function fill(Email $email, DesignExport $export, array &$problems): ?RuleValues
    {
        $language = $this->languages->mauticLanguage($export->html, $problems);
        if (null !== $language) {
            $email->setLanguage($language);
        }

        $ruleValues = $this->matcher->ruleValues($export->tags, $language, $problems);
        if (null === $ruleValues) {
            return null;
        }

        $emailId        = $email->getId();
        $previousValues = null === $emailId ? RuleValues::none() : $this->store->emailRuleValues((int) $emailId);
        $ownedValues    = $this->writer->write($email, $ruleValues, $previousValues, $problems);

        return RuleValues::fromRow($ownedValues->toRow(), $ruleValues->ruleLabels);
    }

    /**
     * Save the settings the rules own in the saved email, so the next export of the design can replace them.
     *
     * @param Email              $email       Saved email
     * @param RuleValues|null    $ownedValues Settings the rules own, null when the rule tables are missing
     * @param \DateTimeImmutable $now         Current time
     *
     * @return void
     */
    public function saveOwnedValues(Email $email, ?RuleValues $ownedValues, \DateTimeImmutable $now): void
    {
        $emailId = $email->getId();
        if (null !== $ownedValues && null !== $emailId) {
            $this->store->saveEmailRuleValues((int) $emailId, $ownedValues, $now);
        }
    }
}
