<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\TagRule;

use Mautic\EmailBundle\Entity\Email;
use MauticPlugin\RgeStudioConnectorBundle\Import\ConnectorConfigurationException;
use MauticPlugin\RgeStudioConnectorBundle\Import\DesignLanguageReader;
use MauticPlugin\RgeStudioConnectorBundle\Payload\DesignExport;
use MauticPlugin\RgeStudioConnectorBundle\Settings\ConnectorSettings;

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
     * Without the rule tables no rule applies, the email says why and the import goes on.
     *
     * @param Email                       $email    Email being saved
     * @param DesignExport                $export   Export being imported
     * @param array<string, list<string>> $problems Problems by marker kind, added to
     *
     * @return RuleValues|null Settings to keep as the rules' last writes, with the labels of the rules applied, or null
     *                         when the rule tables are missing
     */
    public function fill(Email $email, DesignExport $export, array &$problems): ?RuleValues
    {
        $language = $this->languages->mauticLanguage($export->html, $problems);
        if (null !== $language) {
            $email->setLanguage($language);
        }

        try {
            $this->store->checkTables();
        } catch (ConnectorConfigurationException) {
            $problems[ConnectorSettings::MARKER_OTHER][] = 'The tag rule tables are missing, so no tag rule was applied.';

            return null;
        }

        $ruleValues     = $this->matcher->ruleValues($export->tags, $language, $problems);
        $emailId        = $email->getId();
        $previousValues = null === $emailId ? RuleValues::none() : $this->store->emailRuleValues((int) $emailId);
        $isEmailSaved   = null === $emailId || $this->store->isEmailSavedSinceRulesWrote((int) $emailId);
        $keptValues     = $this->writer->write($email, $ruleValues, $previousValues, $problems, $isEmailSaved);

        return RuleValues::fromRow($keptValues->toRow(), $ruleValues->ruleLabels);
    }

    /**
     * Save the rules' last writes for the saved email, so the next export of the design can replace them.
     *
     * @param Email              $email      Saved email
     * @param RuleValues|null    $keptValues Settings to keep as the rules' last writes, null when the rule tables are
     *                                       missing
     * @param \DateTimeImmutable $now        Current time
     *
     * @return void
     */
    public function saveKeptValues(Email $email, ?RuleValues $keptValues, \DateTimeImmutable $now): void
    {
        $emailId = $email->getId();
        if (null !== $keptValues && null !== $emailId) {
            $this->store->saveEmailRuleValues((int) $emailId, $keptValues, $now);
        }
    }
}
