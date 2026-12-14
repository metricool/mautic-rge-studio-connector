<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Unit\Form;

use MauticPlugin\RgeStudioConnectorBundle\Form\Type\TagRuleType;
use MauticPlugin\RgeStudioConnectorBundle\Import\DesignLanguageReader;
use MauticPlugin\RgeStudioConnectorBundle\Tests\Unit\SettingsStub;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\OptionsResolver\Exception\InvalidOptionsException;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;

final class TagRuleTypeTest extends TestCase
{
    /**
     * The categories and segments to offer are lists, empty unless the page gives them.
     *
     * @return void
     */
    public function testChoicesDefaultToNone(): void
    {
        $options = $this->resolver()->resolve();

        self::assertSame([], $options['category_choices']);
        self::assertSame([], $options['segment_choices']);
    }

    /**
     * Choices that are not a list are rejected.
     *
     * @dataProvider choiceOptions
     *
     * @param string $option Option name
     *
     * @return void
     */
    #[DataProvider('choiceOptions')]
    public function testChoicesMustBeAList(string $option): void
    {
        $this->expectException(InvalidOptionsException::class);
        $this->resolver()->resolve([$option => 'Press (3)']);
    }

    /**
     * Options that hold the choices to offer.
     *
     * @return iterable<string, array{string}>
     */
    public static function choiceOptions(): iterable
    {
        yield 'categories' => ['category_choices'];
        yield 'segments' => ['segment_choices'];
    }

    /**
     * Options resolver set up by the rule form.
     *
     * @return OptionsResolver
     */
    private function resolver(): OptionsResolver
    {
        $resolver = new OptionsResolver();
        (new TagRuleType(new DesignLanguageReader(SettingsStub::create()), $this->createMock(TranslatorInterface::class)))->configureOptions($resolver);

        return $resolver;
    }
}
