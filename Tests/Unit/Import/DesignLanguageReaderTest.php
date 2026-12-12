<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Unit\Import;

use MauticPlugin\RgeStudioConnectorBundle\Import\DesignLanguageReader;
use MauticPlugin\RgeStudioConnectorBundle\Settings\ConnectorSettings;
use MauticPlugin\RgeStudioConnectorBundle\Tests\Unit\SettingsStub;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DesignLanguageReaderTest extends TestCase
{
    /**
     * The language comes from the html element's lang attribute, without its region unless the region is listed.
     *
     * @dataProvider languages
     *
     * @param string      $html     Design HTML
     * @param string|null $expected Mautic language
     *
     * @return void
     */
    #[DataProvider('languages')]
    public function testLanguage(string $html, ?string $expected): void
    {
        $problems = $this->problems();

        self::assertSame($expected, (new DesignLanguageReader(SettingsStub::create()))->mauticLanguage($html, $problems));
        self::assertSame($this->problems(), $problems);
    }

    /**
     * HTML and the Mautic language expected from it.
     *
     * @return iterable<string, array{string, string|null}>
     */
    public static function languages(): iterable
    {
        yield 'bare language' => ['<!DOCTYPE html><html lang="es"><body><p>Hola</p></body></html>', 'es'];
        yield 'upper case' => ['<html lang="EN"><body></body></html>', 'en'];
        yield 'spaces around' => ['<html lang=" de "><body></body></html>', 'de'];
        yield 'region dropped' => ['<html lang="es-ES"><body></body></html>', 'es'];
        yield 'region with underscore dropped' => ['<html lang="fr_FR"><body></body></html>', 'fr'];
        yield 'listed region kept' => ['<html lang="pt-BR"><body></body></html>', 'pt_BR'];
        yield 'listed region in lower case kept' => ['<html lang="pt-br"><body></body></html>', 'pt_BR'];
        yield 'other region of a listed language dropped' => ['<html lang="pt-PT"><body></body></html>', 'pt'];
        yield 'script before the listed region' => ['<html lang="pt-Latn-BR"><body></body></html>', 'pt_BR'];
        yield 'numeric region dropped' => ['<html lang="es-419"><body></body></html>', 'es'];
        yield 'private use part is no region' => ['<html lang="pt-x-br"><body></body></html>', 'pt'];
        yield 'extension part is no region' => ['<html lang="pt-u-rg-br"><body></body></html>', 'pt'];
        yield 'region before a private use part' => ['<html lang="pt-BR-x-test"><body></body></html>', 'pt_BR'];
        yield 'no lang' => ['<html><body></body></html>', null];
        yield 'empty lang' => ['<html lang=""><body></body></html>', null];
        yield 'lang only on body' => ['<html><body lang="es"></body></html>', null];
        yield 'no html element' => ['<p lang="es">Hola</p>', null];
    }

    /**
     * A listed region Mautic does not know falls back to the bare language, and the list may use a dash or any case.
     *
     * @return void
     */
    public function testListedRegions(): void
    {
        $problems = $this->problems();
        $reader   = new DesignLanguageReader(SettingsStub::create(['rge_studio_connector_language_regions' => ['ES-es', 'en_XA', 'es-419']]));

        self::assertSame('es_ES', $reader->mauticLanguage('<html lang="es-ES"></html>', $problems));
        self::assertSame('es_419', $reader->mauticLanguage('<html lang="es-419"></html>', $problems));
        self::assertSame('en', $reader->mauticLanguage('<html lang="en-XA"></html>', $problems));
        self::assertSame('pt', $reader->mauticLanguage('<html lang="pt-BR"></html>', $problems));
        self::assertSame($this->problems(), $problems);
    }

    /**
     * The languages offered for a tag rule are Mautic's languages without a region and the listed regions, and a design
     * in each of them is read as exactly that language, so every offered language can match an export.
     *
     * @return void
     */
    public function testExportLanguageChoices(): void
    {
        $problems = $this->problems();
        $reader   = new DesignLanguageReader(SettingsStub::create(['rge_studio_connector_language_regions' => ['pt-br']]));
        $choices  = $reader->exportLanguageChoices();

        self::assertContains('es', $choices);
        self::assertContains('pt', $choices);
        self::assertContains('pt_BR', $choices);
        self::assertNotContains('es_ES', $choices);
        self::assertNotContains('pt_PT', $choices);
        foreach ($choices as $code) {
            self::assertTrue(!str_contains($code, '_') || 'pt_BR' === $code, $code);
            self::assertSame($code, $reader->mauticLanguage('<html lang="'.str_replace('_', '-', $code).'"></html>', $problems));
        }
        self::assertSame($this->problems(), $problems);
    }

    /**
     * A language Mautic does not know is reported and gives no language.
     *
     * @dataProvider unknownLanguages
     *
     * @param string $lang Value of the lang attribute
     *
     * @return void
     */
    #[DataProvider('unknownLanguages')]
    public function testUnknownLanguageIsReported(string $lang): void
    {
        $problems = $this->problems();

        self::assertNull((new DesignLanguageReader(SettingsStub::create()))->mauticLanguage('<html lang="'.$lang.'"><body></body></html>', $problems));
        self::assertSame(['The design language "'.trim($lang).'" is not a language Mautic knows, so the email language was not set.'], $problems[ConnectorSettings::MARKER_OTHER]);
    }

    /**
     * Language tags Mautic does not know.
     *
     * @return iterable<string, array{string}>
     */
    public static function unknownLanguages(): iterable
    {
        yield 'unknown code' => ['xx'];
        yield 'three letters' => ['fil'];
        yield 'too long' => ['english'];
        yield 'one letter' => ['e'];
        yield 'digits' => ['12-ES'];
        yield 'unknown with region' => [' qq-ES '];
    }

    /**
     * Empty problems by marker kind.
     *
     * @return array<string, list<string>>
     */
    private function problems(): array
    {
        return [ConnectorSettings::MARKER_UNSUBSCRIBE => [], ConnectorSettings::MARKER_IMAGES => [], ConnectorSettings::MARKER_OTHER => []];
    }
}
