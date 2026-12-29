<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Import;

use Mautic\EmailBundle\Entity\Email;
use MauticPlugin\RgeStudioConnectorBundle\Settings\ConnectorSettings;

class SendingWithoutLinkWriter
{
    public const SETTING = 'allowSendingWithoutUnsubscribeLink';

    public const SET_BY_TAG = 'allowSendingWithoutUnsubscribeLinkSetByTag';

    /**
     * Build the writer.
     *
     * @param ConnectorSettings $settings         Plugin settings
     * @param bool              $hasEmailSettings Whether this Mautic's emails keep settings of plugins (7.2 and later)
     */
    public function __construct(private ConnectorSettings $settings, private bool $hasEmailSettings)
    {
    }

    /**
     * Whether this Mautic's emails keep settings of plugins (7.2 and later).
     *
     * @return bool
     */
    public static function mauticHasEmailSettings(): bool
    {
        return EmailImporter::emailHas('setSettings');
    }

    /**
     * Switch the email's setting on when the design has the transactional tag and off when it has not, and tell whether
     * the email may be sent without an unsubscribe link.
     *
     * The setting is written while it still holds what the import wrote last time. Changed by hand in Mautic, it stays
     * in that email, on every later export too, as with the tag rules. Switched on by hand, it becomes the tag's once
     * the design has the tag. The email's other settings stay as they are. Mautic 5.2 has no place for the setting, so
     * there the tag alone tells.
     *
     * @param Email        $email Email being saved
     * @param list<string> $tags  Design tags
     *
     * @return bool
     */
    public function write(Email $email, array $tags): bool
    {
        $isTagged = in_array($this->settings->transactionalTag(), array_map($this->settings->normaliseTag(...), $tags), true);
        if (!$this->hasEmailSettings) {
            return $isTagged;
        }

        $isOn = $this->isOn($email, self::SETTING);
        if ($isOn !== $this->isOn($email, self::SET_BY_TAG) && !($isOn && $isTagged)) {
            return $isOn;
        }

        $this->setBoth($email, $isTagged);

        return $isTagged;
    }

    /**
     * Whether one of the email's settings is on.
     *
     * @param Email  $email Email
     * @param string $name  Name of the setting
     *
     * @return bool
     */
    private function isOn(Email $email, string $name): bool
    {
        return true === ($email->getSettings()[$name] ?? null);
    }

    /**
     * Switch the setting on or off, together with the mark that the tag did it. An email that already has both as
     * asked is not changed.
     *
     * @param Email $email Email
     * @param bool  $isOn  Whether the tag asks for it
     *
     * @return void
     */
    private function setBoth(Email $email, bool $isOn): void
    {
        if ($isOn === $this->isOn($email, self::SETTING) && $isOn === $this->isOn($email, self::SET_BY_TAG)) {
            return;
        }

        $emailSettings = $email->getSettings();
        unset($emailSettings[self::SETTING], $emailSettings[self::SET_BY_TAG]);
        $email->setSettings($isOn ? $emailSettings + [self::SETTING => true, self::SET_BY_TAG => true] : $emailSettings);
    }
}
