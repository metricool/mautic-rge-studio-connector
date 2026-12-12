<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRule;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\TagRuleStore;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

final class TagRuleLanguageTest extends MauticMysqlTestCase
{
    private const NEW = '/s/rge-studio/tag-rules/new';

    private const NEVER_GIVEN = 'An export from RGE Studio never gives this language, so the rule would never apply.';

    /**
     * The Language list offers the languages an export can give: languages without a region, and the regions the
     * setting keeps, pt_BR by default, but not a region an export drops, such as es_ES.
     *
     * @return void
     */
    public function testLanguageListOffersOnlyExportLanguages(): void
    {
        $crawler = $this->client->request('GET', self::NEW);
        $values  = $crawler->filter('#tag_rule_language option')->each(static fn (Crawler $option): string => (string) $option->attr('value'));

        self::assertContains('es', $values);
        self::assertContains('pt_BR', $values);
        self::assertNotContains('es_ES', $values);
        self::assertNotContains('en_US', $values);
    }

    /**
     * A rule saved earlier with a language an export never gives opens with that language, cannot be saved with it, and
     * saves once a language an export gives is chosen, so it is never widened to any language without notice.
     *
     * @return void
     */
    public function testLanguageAnExportNeverGivesIsRejected(): void
    {
        $rule = new TagRule();
        $rule->setTag('pr');
        $rule->setLanguage('es_ES');
        $rule->setFromName('Prensa');
        $id      = (new TagRuleStore($this->em))->insertRule($rule, 'Someone', new \DateTimeImmutable());
        $editUrl = '/s/rge-studio/tag-rules/edit/'.$id;

        $crawler = $this->client->request('GET', $editUrl);
        self::assertSame('es_ES', $crawler->filter('#tag_rule_language option[selected]')->attr('value'));

        $form = $crawler->filter('button[name="tag_rule[buttons][save]"]')->form();
        $form->setValues(['tag_rule[fromName]' => 'Equipo de prensa']);
        $this->client->submit($form);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString(self::NEVER_GIVEN, (string) $this->client->getResponse()->getContent());
        $stored = (new TagRuleStore($this->em))->ruleById($id);
        self::assertNotNull($stored);
        self::assertSame('es_ES', $stored->getLanguage());
        self::assertSame('Prensa', $stored->getFromName());

        $crawler = $this->client->request('GET', $editUrl);
        $form    = $crawler->filter('button[name="tag_rule[buttons][save]"]')->form();
        $form->setValues(['tag_rule[language]' => 'es', 'tag_rule[fromName]' => 'Equipo de prensa']);
        $this->client->submit($form);

        self::assertStringNotContainsString(self::NEVER_GIVEN, (string) $this->client->getResponse()->getContent());
        $stored = (new TagRuleStore($this->em))->ruleById($id);
        self::assertNotNull($stored);
        self::assertSame('es', $stored->getLanguage());
        self::assertSame('Equipo de prensa', $stored->getFromName());
    }
}
