<?php

declare(strict_types=1);

namespace App\Tests\Unit\UI\Web\Twig;

use App\UI\Web\Twig\DecimalExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class DecimalExtensionTest extends TestCase
{
    private const string NBSP = "\u{00A0}";

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function decimals(): iterable
    {
        yield 'montant converti' => ['108.50', '108,50'];
        yield 'entier' => ['100', '100'];
        yield 'zéros finaux gardés' => ['100.00', '100,00'];
        yield 'mille' => ['1000', '1' . self::NBSP . '000'];
        yield 'millions' => ['1234567.89', '1' . self::NBSP . '234' . self::NBSP . '567,89'];
        yield 'plafond' => ['1000000000', '1' . self::NBSP . '000' . self::NBSP . '000' . self::NBSP . '000'];
        yield 'moins de mille' => ['999.9', '999,9'];
        yield 'négatif' => ['-1234.5', '-1' . self::NBSP . '234,5'];
        yield 'zéro' => ['0', '0'];
        // Au-delà de la précision d'un float (15 à 17 chiffres significatifs) : rendu exact
        yield 'au-delà du float' => ['12345678901234567890.123456789012', '12' . self::NBSP . '345' . self::NBSP . '678' . self::NBSP . '901' . self::NBSP . '234' . self::NBSP . '567' . self::NBSP . '890,123456789012'];
    }

    #[DataProvider('decimals')]
    public function testDecimalUsesFrenchSeparatorsAndKeepsEveryDecimal(string $value, string $expected): void
    {
        self::assertSame($expected, DecimalExtension::decimal($value));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function rates(): iterable
    {
        yield 'taux à 3 décimales complété' => ['1.085', '1,0850'];
        yield 'taux à 4 décimales' => ['1.0850', '1,0850'];
        yield 'taux entier' => ['1', '1,0000'];
        yield 'une décimale' => ['162.3', '162,3000'];
        yield 'milliers' => ['17543.21', '17' . self::NBSP . '543,2100'];
        yield '12 décimales non tronquées' => ['0.921658986175', '0,921658986175'];
        yield '12 décimales dont des zéros finaux' => ['0.000123456700', '0,000123456700'];
    }

    #[DataProvider('rates')]
    public function testRateHasAtLeastFourDecimalsWithoutTruncation(string $value, string $expected): void
    {
        self::assertSame($expected, DecimalExtension::rate($value));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidValues(): iterable
    {
        yield 'float' => [108.5];
        yield 'entier' => [100];
        yield 'null' => [null];
        yield 'virgule' => ['108,50'];
        yield 'exposant' => ['1e3'];
        yield 'signe +' => ['+1'];
        yield 'séparateur de milliers' => ['1 000'];
        yield 'point final' => ['1.'];
        yield 'vide' => [''];
        yield 'retour à la ligne final' => ["1\n"];
    }

    #[DataProvider('invalidValues')]
    public function testRefusesAnythingButADecimalString(mixed $value): void
    {
        $this->expectException(\InvalidArgumentException::class);

        DecimalExtension::decimal($value);
    }

    #[DataProvider('invalidValues')]
    public function testRateRefusesAnythingButADecimalString(mixed $value): void
    {
        $this->expectException(\InvalidArgumentException::class);

        DecimalExtension::rate($value);
    }

    public function testFiltersAreRegisteredInTwig(): void
    {
        $twig = new Environment(new ArrayLoader([
            'page' => '{{ amount|fr_decimal }} USD, taux {{ rate|fr_rate }}',
        ]));
        $twig->addExtension(new DecimalExtension());

        self::assertSame('108,50 USD, taux 1,0850', $twig->render('page', ['amount' => '108.50', 'rate' => '1.085']));
    }

    public function testFloatIsRefusedInATemplate(): void
    {
        $twig = new Environment(new ArrayLoader(['page' => '{{ rate|fr_rate }}']));
        $twig->addExtension(new DecimalExtension());

        $this->expectException(\Twig\Error\RuntimeError::class);
        $this->expectExceptionMessage('A decimal string is expected, got float.');

        $twig->render('page', ['rate' => 1.085]);
    }
}
