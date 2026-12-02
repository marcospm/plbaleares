<?php

namespace App\Tests\Unit;

use App\Service\AliasAnonimo;
use PHPUnit\Framework\TestCase;

class AliasAnonimoTest extends TestCase
{
    public function testSoloAceptaNombresDeLasListas(): void
    {
        $alias = new AliasAnonimo();

        self::assertTrue($alias->esValido('Halcón Sereno'));
        self::assertTrue($alias->esValido('Águila Serena'));
        self::assertTrue($alias->esValido('Halcón Sereno 12'));
        self::assertFalse($alias->esValido('Águila Sereno'));
        self::assertFalse($alias->esValido('Halcón Sereno 7'));
        self::assertFalse($alias->esValido('Admin Supremo'));
        self::assertFalse($alias->esValido('Halcón'));
        self::assertFalse($alias->esValido(''));
    }

    public function testSugiereUnNombreLibreYValido(): void
    {
        $alias = new AliasAnonimo();
        $sugerido = $alias->sugerir(function (array $candidatos): array {
            return array_slice($candidatos, 0, -1);
        });

        self::assertTrue($alias->esValido($sugerido));
    }

    public function testSiElNombreEstaOcupadoPruebaOtro(): void
    {
        $alias = new AliasAnonimo();
        $sugerido = $alias->sugerir(function (array $candidatos): array {
            return array_values(array_filter(
                $candidatos,
                static fn (string $candidato): bool => !preg_match('/\d/', $candidato)
            ));
        });

        self::assertMatchesRegularExpression('/ \d{2}$/', $sugerido);
        self::assertTrue($alias->esValido($sugerido));
    }
}
