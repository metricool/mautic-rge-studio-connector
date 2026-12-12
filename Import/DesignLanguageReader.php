<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Import;

use Mautic\LeadBundle\Helper\FormFieldHelper;
use MauticPlugin\RgeStudioConnectorBundle\Settings\ConnectorSettings;
use Symfony\Component\DomCrawler\Crawler;

class DesignLanguageReader
{
    /**
     * Language codes Mautic offers for an email, null until first needed.
     *
     * @var list<string>|null
     */
    private ?array $mauticLanguages = null;

    /**
     * Build the reader.
     *
     * @param ConnectorSettings $settings Plugin settings
     */
    public function __construct(private ConnectorSettings $settings)
    {
    }

    /**
     * Mautic language of a design, read from the lang attribute of its html element.
     *
     * RGE Studio writes that attribute from the design's Language setting. The region is dropped (es-ES becomes es)
     * unless the setting rge_studio_connector_language_regions lists the code (pt-BR stays pt_BR). A design without
     * a language gives null. A language Mautic does not know gives null and a problem.
     *
     * @param string                      $html     Design HTML
     * @param array<string, list<string>> $problems Problems by marker kind, added to
     *
     * @return string|null
     */
    public function mauticLanguage(string $html, array &$problems): ?string
    {
        $attribute = trim($this->langAttribute($html));
        if ('' === $attribute) {
            return null;
        }

        $language = $this->knownLanguage($attribute);
        if (null === $language) {
            $problems[ConnectorSettings::MARKER_OTHER][] = 'The design language "'.$attribute.'" is not a language Mautic knows, so the email language was not set.';
        }

        return $language;
    }

    /**
     * Languages an export can give a design, label to code: Mautic's languages without a region, and the ones with a
     * region that the setting rge_studio_connector_language_regions lists.
     *
     * @return array<string, string>
     */
    public function exportLanguageChoices(): array
    {
        $choices = [];
        foreach (FormFieldHelper::getLocaleChoices() as $label => $code) {
            if (!str_contains($code, '_') || $this->isKeptRegion($code)) {
                $choices[$label] = $code;
            }
        }

        return $choices;
    }

    /**
     * Value of the lang attribute of the html element, empty when there is none.
     *
     * @param string $html Design HTML
     *
     * @return string
     */
    private function langAttribute(string $html): string
    {
        $element = (new Crawler($html))->filterXPath('//html');

        return $element->count() > 0 ? (string) $element->attr('lang') : '';
    }

    /**
     * Mautic language code for an HTML language tag, null when Mautic knows neither the listed region nor the language.
     *
     * @param string $attribute HTML language tag, such as es-ES
     *
     * @return string|null
     */
    private function knownLanguage(string $attribute): ?string
    {
        $parts    = preg_split('/[-_]/', $attribute) ?: [];
        $language = strtolower((string) array_shift($parts));
        $region   = $this->region($parts);
        if (null !== $region) {
            $regionalCode = $language.'_'.$region;
            if ($this->isKeptRegion($regionalCode) && $this->isMauticLanguage($regionalCode)) {
                return $regionalCode;
            }
        }

        return $this->isMauticLanguage($language) ? $language : null;
    }

    /**
     * Region subtag in upper case: the first one of 2 letters or 3 digits before any extension or private use part.
     *
     * A single character subtag, such as x or u, starts those parts, so nothing after it is a region (RFC 5646).
     *
     * @param list<string> $subtags Subtags after the language
     *
     * @return string|null
     */
    private function region(array $subtags): ?string
    {
        foreach ($subtags as $subtag) {
            if (1 === strlen($subtag)) {
                return null;
            }
            if (1 === preg_match('/^([a-z]{2}|\d{3})$/i', $subtag)) {
                return strtoupper($subtag);
            }
        }

        return null;
    }

    /**
     * Whether the setting rge_studio_connector_language_regions lists the code.
     *
     * @param string $code Language code with its region, such as pt_BR
     *
     * @return bool
     */
    private function isKeptRegion(string $code): bool
    {
        $listedCodes = array_map(static fn (string $listedCode): string => strtolower(str_replace('-', '_', $listedCode)), $this->settings->keptLanguageRegions());

        return in_array(strtolower($code), $listedCodes, true);
    }

    /**
     * Whether Mautic offers the code as an email language.
     *
     * @param string $code Language code
     *
     * @return bool
     */
    private function isMauticLanguage(string $code): bool
    {
        $this->mauticLanguages ??= array_values(array_map('strval', FormFieldHelper::getLocaleChoices()));

        return in_array($code, $this->mauticLanguages, true);
    }
}
