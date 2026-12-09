<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Unit\TagRule;

use Mautic\EmailBundle\Entity\Email;
use MauticPlugin\RgeStudioConnectorBundle\Import\DesignLanguageReader;
use MauticPlugin\RgeStudioConnectorBundle\Payload\DesignExport;
use MauticPlugin\RgeStudioConnectorBundle\Payload\DesignExportParser;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\EmailSettingsFiller;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\RuleValues;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\RuleValuesWriter;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\TagRuleMatcher;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\TagRuleStore;
use PHPUnit\Framework\TestCase;

final class EmailSettingsFillerTest extends TestCase
{
    /**
     * The language is set, the rules for the design are written against what they wrote before, and the labels stay.
     *
     * @return void
     */
    public function testFillsLanguageAndRuleValues(): void
    {
        $email = $this->savedEmail(12);
        $store = $this->createMock(TagRuleStore::class);
        $store->expects(self::once())->method('emailRuleValues')->with(12)->willReturn(RuleValues::fromRow([RuleValues::FROM_NAME => 'Old']));
        $writer = $this->createMock(RuleValuesWriter::class);
        $writer->expects(self::once())->method('write')
            ->with($email, self::isInstanceOf(RuleValues::class), self::callback(static fn (RuleValues $previous): bool => 'Old' === $previous->value(RuleValues::FROM_NAME)))
            ->willReturn(RuleValues::fromRow([RuleValues::FROM_NAME => 'Press']));
        $problems = [];

        $ownedValues = $this->filler('es', RuleValues::fromRow([RuleValues::FROM_NAME => 'Press'], ['pr']), $writer, $store)->fill($email, $this->export(), $problems);

        self::assertSame('es', $email->getLanguage());
        self::assertNotNull($ownedValues);
        self::assertSame('Press', $ownedValues->value(RuleValues::FROM_NAME));
        self::assertSame(['pr'], $ownedValues->ruleLabels);
    }

    /**
     * A new email has no earlier values, and a design without a language leaves the email language alone.
     *
     * @return void
     */
    public function testNewEmailWithoutLanguage(): void
    {
        $email = new Email();
        $email->setLanguage('de');
        $store = $this->createMock(TagRuleStore::class);
        $store->expects(self::never())->method('emailRuleValues');
        $writer = $this->createMock(RuleValuesWriter::class);
        $writer->expects(self::once())->method('write')
            ->with($email, self::anything(), self::callback(static fn (RuleValues $previous): bool => RuleValues::none()->toRow() === $previous->toRow()))
            ->willReturn(RuleValues::none());
        $problems = [];

        $this->filler(null, RuleValues::none(), $writer, $store)->fill($email, $this->export(), $problems);

        self::assertSame('de', $email->getLanguage());
    }

    /**
     * Without the rule tables nothing is written and nothing is saved.
     *
     * @return void
     */
    public function testMissingTablesWriteNothing(): void
    {
        $store = $this->createMock(TagRuleStore::class);
        $store->expects(self::never())->method('emailRuleValues');
        $store->expects(self::never())->method('saveEmailRuleValues');
        $writer = $this->createMock(RuleValuesWriter::class);
        $writer->expects(self::never())->method('write');
        $email    = $this->savedEmail(12);
        $problems = [];
        $filler   = $this->filler('es', null, $writer, $store);

        self::assertNull($filler->fill($email, $this->export(), $problems));
        $filler->saveOwnedValues($email, null, new \DateTimeImmutable());
    }

    /**
     * The values the rules own are saved for a saved email only.
     *
     * @return void
     */
    public function testSaveOwnedValues(): void
    {
        $values = RuleValues::fromRow([RuleValues::FROM_NAME => 'Press']);
        $now    = new \DateTimeImmutable();
        $store  = $this->createMock(TagRuleStore::class);
        $store->expects(self::once())->method('saveEmailRuleValues')->with(12, $values, $now);
        $filler = $this->filler(null, RuleValues::none(), $this->createMock(RuleValuesWriter::class), $store);

        $filler->saveOwnedValues($this->savedEmail(12), $values, $now);
        $filler->saveOwnedValues(new Email(), $values, $now);
    }

    /**
     * The table check is the store's.
     *
     * @return void
     */
    public function testCheckTables(): void
    {
        $store = $this->createMock(TagRuleStore::class);
        $store->expects(self::once())->method('checkTables');

        $this->filler(null, RuleValues::none(), $this->createMock(RuleValuesWriter::class), $store)->checkTables();
    }

    /**
     * Filler over a reader and a matcher that give fixed answers.
     *
     * @param string|null      $language   Language the reader gives
     * @param RuleValues|null  $ruleValues Values the matcher gives, null for missing tables
     * @param RuleValuesWriter $writer     Writer
     * @param TagRuleStore     $store      Store
     *
     * @return EmailSettingsFiller
     */
    private function filler(?string $language, ?RuleValues $ruleValues, RuleValuesWriter $writer, TagRuleStore $store): EmailSettingsFiller
    {
        $languages = $this->createMock(DesignLanguageReader::class);
        $languages->method('mauticLanguage')->willReturn($language);
        $matcher = $this->createMock(TagRuleMatcher::class);
        $matcher->method('ruleValues')->with(['pr'], $language)->willReturn($ruleValues);

        return new EmailSettingsFiller($languages, $matcher, $writer, $store);
    }

    /**
     * Email with an id, as after a save.
     *
     * @param int $id Email id
     *
     * @return Email
     */
    private function savedEmail(int $id): Email
    {
        $email = new Email();
        (new \ReflectionProperty(Email::class, 'id'))->setValue($email, $id);

        return $email;
    }

    /**
     * Export of a design tagged pr.
     *
     * @return DesignExport
     */
    private function export(): DesignExport
    {
        return (new DesignExportParser())->parse((string) json_encode([
            'html'     => '<html lang="es"><body></body></html>',
            'edit_url' => 'https://reallygoodemails.com/app/1/2/3/1234567/edit/message',
            'tags'     => ['pr'],
        ]));
    }
}
