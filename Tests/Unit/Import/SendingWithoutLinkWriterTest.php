<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Unit\Import;

use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Validator\ValidEmailLinks;
use MauticPlugin\RgeStudioConnectorBundle\Import\SendingWithoutLinkWriter;
use MauticPlugin\RgeStudioConnectorBundle\Tests\Unit\SettingsStub;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SendingWithoutLinkWriterTest extends TestCase
{
    private const SET_BY_TAG  = ['allowSendingWithoutUnsubscribeLink' => true, 'allowSendingWithoutUnsubscribeLinkSetByTag' => true];
    private const SET_BY_HAND = ['allowSendingWithoutUnsubscribeLink' => true];
    private const OFF_BY_HAND = ['allowSendingWithoutUnsubscribeLinkSetByTag' => true];

    /**
     * The settings after an import, and whether the email may be sent without a link, for every state the email can be
     * in, with and without the tag.
     *
     * @dataProvider imports
     *
     * @param array<mixed> $settingsBefore Settings of the email before the import
     * @param list<string> $tags           Design tags
     * @param array<mixed> $settingsAfter  Settings of the email after the import
     * @param bool         $isAllowed      Whether the email may be sent without a link
     *
     * @return void
     */
    #[DataProvider('imports')]
    public function testSettingFollowsTheTagUntilItIsChangedByHand(array $settingsBefore, array $tags, array $settingsAfter, bool $isAllowed): void
    {
        $this->skipWithoutEmailSettings();
        $email = new Email();
        $email->setSettings($settingsBefore);

        self::assertSame($isAllowed, $this->writer()->write($email, $tags));
        self::assertSame($settingsAfter, $email->getSettings());
    }

    /**
     * States of the email before an import, the design tags and the outcome.
     *
     * @return iterable<string, array{array<mixed>, list<string>, array<mixed>, bool}>
     */
    public static function imports(): iterable
    {
        yield 'never set, no tag' => [[], ['news'], [], false];
        yield 'never set, tag' => [[], ['news', 'transactional'], self::SET_BY_TAG, true];
        yield 'never set, tag in another case with spaces' => [[], [' Transactional '], self::SET_BY_TAG, true];
        yield 'never set, longer tag' => [[], ['transactional-news'], [], false];
        yield 'set by the tag, tag still there' => [self::SET_BY_TAG, ['transactional'], self::SET_BY_TAG, true];
        yield 'set by the tag, tag removed' => [self::SET_BY_TAG, [], [], false];
        yield 'switched on by hand, no tag' => [self::SET_BY_HAND, [], self::SET_BY_HAND, true];
        yield 'switched on by hand, tag added' => [self::SET_BY_HAND, ['transactional'], self::SET_BY_TAG, true];
        yield 'switched off by hand, tag still there' => [self::OFF_BY_HAND, ['transactional'], self::OFF_BY_HAND, false];
        yield 'switched off by hand, tag removed' => [self::OFF_BY_HAND, [], self::OFF_BY_HAND, false];
        yield 'other settings, tag' => [['color' => 'red'], ['transactional'], ['color' => 'red', ...self::SET_BY_TAG], true];
        yield 'other settings, tag removed' => [['color' => 'red', ...self::SET_BY_TAG, 'size' => 2], [], ['color' => 'red', 'size' => 2], false];
        yield 'other settings with numbers as names, tag' => [[7 => 'red', 3 => 'blue'], ['transactional'], [7 => 'red', 3 => 'blue', ...self::SET_BY_TAG], true];
        yield 'other settings with numbers as names, tag removed' => [[7 => 'red'] + self::SET_BY_TAG, [], [7 => 'red'], false];
        yield 'a value that is not true counts as off' => [['allowSendingWithoutUnsubscribeLink' => '1'], [], ['allowSendingWithoutUnsubscribeLink' => '1'], false];
    }

    /**
     * An email that already has the setting as the tag asks is not written again.
     *
     * @return void
     */
    public function testEmailIsNotWrittenWhenNothingChanges(): void
    {
        $this->skipWithoutEmailSettings();
        $writer = $this->writer();

        $emailWithTheSetting = $this->createMock(Email::class);
        $emailWithTheSetting->method('getSettings')->willReturn(self::SET_BY_TAG);
        $emailWithTheSetting->expects(self::never())->method('setSettings');
        self::assertTrue($writer->write($emailWithTheSetting, ['transactional']));

        $emailWithoutTheSetting = $this->createMock(Email::class);
        $emailWithoutTheSetting->method('getSettings')->willReturn([]);
        $emailWithoutTheSetting->expects(self::never())->method('setSettings');
        self::assertFalse($writer->write($emailWithoutTheSetting, []));
    }

    /**
     * The tag can be changed in the settings.
     *
     * @return void
     */
    public function testTagComesFromTheSettings(): void
    {
        $writer = $this->writer(false, ['rge_studio_connector_transactional_tag' => ' No-Link ']);

        self::assertTrue($writer->write(new Email(), ['no-link']));
        self::assertFalse($writer->write(new Email(), ['transactional']));
    }

    /**
     * Where Mautic's emails keep no settings of plugins, the tag alone tells and the email is not touched.
     *
     * @return void
     */
    public function testTagAloneTellsWithoutEmailSettings(): void
    {
        $email   = new Email();
        $changes = $email->getChanges();

        self::assertTrue($this->writer(false)->write($email, ['transactional']));
        self::assertFalse($this->writer(false)->write($email, ['news']));
        self::assertSame($changes, $email->getChanges());
    }

    /**
     * Emails keep settings of plugins exactly in the Mautic versions that also have Mautic's own link rule (7.2 and
     * later).
     *
     * @return void
     */
    public function testEmailSettingsAreFoundFromMautic72(): void
    {
        self::assertSame(class_exists(ValidEmailLinks::class), SendingWithoutLinkWriter::mauticHasEmailSettings());
    }

    /**
     * Skip a test that needs emails that keep settings of plugins.
     *
     * @return void
     */
    private function skipWithoutEmailSettings(): void
    {
        if (!SendingWithoutLinkWriter::mauticHasEmailSettings()) {
            self::markTestSkipped('Emails of this Mautic keep no settings of plugins.');
        }
    }

    /**
     * Writer over the given settings.
     *
     * @param bool                 $hasEmailSettings Whether emails keep settings of plugins
     * @param array<string, mixed> $parameters       Settings to change
     *
     * @return SendingWithoutLinkWriter
     */
    private function writer(bool $hasEmailSettings = true, array $parameters = []): SendingWithoutLinkWriter
    {
        return new SendingWithoutLinkWriter(SettingsStub::create($parameters), $hasEmailSettings);
    }
}
