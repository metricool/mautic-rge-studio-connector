<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\LeadList;
use MauticPlugin\RgeStudioConnectorBundle\Entity\TagRule;
use MauticPlugin\RgeStudioConnectorBundle\TagRule\TagRuleStore;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

final class TagRuleSegmentFieldTest extends MauticMysqlTestCase
{
    private const NEW = '/s/rge-studio/tag-rules/new';

    private const MISSING_SEGMENT_ID = 999999;

    /**
     * The form offers the published segments, as the segment list of an email does, and not the unpublished ones.
     *
     * @return void
     */
    public function testFormOffersThePublishedSegments(): void
    {
        $german      = $this->segment('Affiliates DE');
        $unpublished = $this->segment('Hidden', false);

        $crawler = $this->client->request('GET', self::NEW);
        $options = $crawler->filter('select#tag_rule_segmentIds[multiple] option');

        self::assertContains((string) $german->getId(), $options->each(static fn (Crawler $option): string => (string) $option->attr('value')));
        self::assertNotContains((string) $unpublished->getId(), $options->each(static fn (Crawler $option): string => (string) $option->attr('value')));
        self::assertContains('Affiliates DE ('.$german->getId().')', $options->each(static fn (Crawler $option): string => trim($option->text())));

        $field = $crawler->filter('select#tag_rule_segmentIds');
        $label = $crawler->filter('label[for="tag_rule_segmentIds"]');
        self::assertSame('tag_rule[segmentIds][]', $field->attr('name'));
        self::assertStringContainsString('form-control', (string) $field->attr('class'));
        self::assertNull($field->attr('required'));
        self::assertSame('Segments', trim($label->text()));
        self::assertStringContainsString('control-label', (string) $label->attr('class'));
        self::assertStringContainsString('Set only on segment emails. Campaign emails have no segments.', (string) $this->client->getResponse()->getContent());
    }

    /**
     * A rule that gives only segments is saved with them, listed with their names, opens with them selected, and loses
     * them when they are unselected.
     *
     * @return void
     */
    public function testRuleWithSegmentsIsSavedAndListed(): void
    {
        $german   = $this->segment('Affiliates DE');
        $austrian = $this->segment('Affiliates AT');

        $this->saveForm(self::NEW, ['tag' => 'affiliates', 'language' => 'de', 'segmentIds' => [(string) $german->getId(), (string) $austrian->getId()]]);

        $rules = $this->store()->allRules();
        self::assertCount(1, $rules);
        $expectedIds = [(int) $german->getId(), (int) $austrian->getId()];
        sort($expectedIds);
        self::assertSame($expectedIds, $rules[0]->getSegmentIds());

        $listedNames = $this->client->request('GET', '/s/rge-studio/tag-rules')->filter('#rge-tag-rule-'.$rules[0]->getId().' .rge-tag-rule-segments div');
        self::assertEqualsCanonicalizing(
            ['Affiliates DE ('.$german->getId().')', 'Affiliates AT ('.$austrian->getId().')'],
            $listedNames->each(static fn (Crawler $name): string => trim($name->text()))
        );

        $editUrl         = '/s/rge-studio/tag-rules/edit/'.$rules[0]->getId();
        $editPage        = $this->client->request('GET', $editUrl);
        $selectedOptions = $editPage->filter('#tag_rule_segmentIds option[selected]');
        self::assertEqualsCanonicalizing(array_map('strval', $expectedIds), $selectedOptions->each(static fn (Crawler $option): string => (string) $option->attr('value')));
        self::assertStringNotContainsString('is not available', $editPage->filter('#tag_rule_segmentIds')->text());

        $this->saveForm($editUrl, ['fromName' => 'Affiliates', 'segmentIds' => []]);

        $savedRule = $this->store()->ruleById((int) $rules[0]->getId());
        self::assertNotNull($savedRule);
        self::assertSame([], $savedRule->getSegmentIds());
        self::assertSame('Affiliates', $savedRule->getFromName());
    }

    /**
     * A rule whose segment is no longer offered opens with that segment selected and named as not available, and keeps
     * it when another setting is saved, so the export still flags it.
     *
     * @return void
     */
    public function testSegmentNoLongerOfferedIsKept(): void
    {
        $rule = new TagRule();
        $rule->setTag('affiliates');
        $rule->setFromName('Affiliates');
        $rule->setSegmentIds([self::MISSING_SEGMENT_ID]);
        $id      = $this->store()->insertRule($rule, 'Someone', new \DateTimeImmutable());
        $editUrl = '/s/rge-studio/tag-rules/edit/'.$id;

        $selectedOption = $this->client->request('GET', $editUrl)->filter('#tag_rule_segmentIds option[selected]');
        self::assertSame((string) self::MISSING_SEGMENT_ID, $selectedOption->attr('value'));
        self::assertSame('Segment '.self::MISSING_SEGMENT_ID.' is not available', trim($selectedOption->text()));

        $segmentCell = $this->client->request('GET', '/s/rge-studio/tag-rules')->filter('#rge-tag-rule-'.$id.' .rge-tag-rule-segments');
        self::assertSame('Segment '.self::MISSING_SEGMENT_ID.' is not available', trim($segmentCell->text()));

        $this->saveForm($editUrl, ['fromName' => 'Affiliates office', 'segmentIds' => [(string) self::MISSING_SEGMENT_ID]]);

        $storedRule = $this->store()->ruleById($id);
        self::assertNotNull($storedRule);
        self::assertSame('Affiliates office', $storedRule->getFromName());
        self::assertSame([self::MISSING_SEGMENT_ID], $storedRule->getSegmentIds());
    }

    /**
     * Open a form, change the given rule fields and press Save. A list value replaces the field's selected options.
     *
     * @param string                             $url    Form address
     * @param array<string, string|list<string>> $fields Rule field values by field name
     *
     * @return void
     */
    private function saveForm(string $url, array $fields): void
    {
        $crawler = $this->client->request('GET', $url);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $form   = $crawler->filter('button[name="tag_rule[buttons][save]"]')->form();
        $values = $form->getPhpValues();
        self::assertIsArray($values['tag_rule']);
        $values['tag_rule'] = $fields + $values['tag_rule'];
        $this->client->request('POST', $form->getUri(), $values);

        self::assertStringNotContainsString('has-error', (string) $this->client->getResponse()->getContent());
    }

    /**
     * Saved segment.
     *
     * @param string $name        Name
     * @param bool   $isPublished Whether it is published
     *
     * @return LeadList
     */
    private function segment(string $name, bool $isPublished = true): LeadList
    {
        $segment = new LeadList();
        $segment->setName($name);
        $segment->setAlias('rge-'.strtolower(str_replace(' ', '-', $name)));
        $segment->setPublicName($name);
        $segment->setIsPublished($isPublished);
        $segment->setIsGlobal(true);
        $this->em->persist($segment);
        $this->em->flush();

        return $segment;
    }

    /**
     * Store over the test database.
     *
     * @return TagRuleStore
     */
    private function store(): TagRuleStore
    {
        return new TagRuleStore($this->em);
    }
}
