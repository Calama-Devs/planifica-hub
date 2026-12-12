<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Validation\ValidadorNomeCompleto;
use CodeIgniter\Test\CIUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ValidadorNomeCompletoTest extends CIUnitTestCase
{
    private ValidadorNomeCompleto $validador;

    protected function setUp(): void
    {
        parent::setUp();

        $this->validador = new ValidadorNomeCompleto();
    }

    public function testNormalizaEspacosNasPontasERepetidosEntreAsPalavras(): void
    {
        $this->assertSame('Maria da Silva', $this->validador->normalizar("  Maria \t da   Silva  "));
    }

    #[DataProvider('provedorNomesValidos')]
    public function testAceitaNomesValidos(string $nome): void
    {
        $this->assertNull($this->validador->obterErro($nome));
        $this->assertTrue($this->validador->validar($nome));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function provedorNomesValidos(): array
    {
        return [
            'comprimento mínimo'    => [str_repeat('a', ValidadorNomeCompleto::COMPRIMENTO_MINIMO)],
            'comprimento máximo'    => [str_repeat('a', ValidadorNomeCompleto::COMPRIMENTO_MAXIMO)],
            'acentos e espaços'     => ['José da Conceição'],
            'apóstrofo tipográfico' => ['João D’Ávila'],
            'apóstrofo e hífen'     => ["Ana-Clara O'Neil"],
        ];
    }

    #[DataProvider('provedorNomesInvalidos')]
    public function testRecusaNomesInvalidosComMensagemDoPrimeiroErro(string $nome, string $mensagem): void
    {
        $this->assertSame($mensagem, $this->validador->obterErro($nome));
        $this->assertFalse($this->validador->validar($nome));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function provedorNomesInvalidos(): array
    {
        return [
            'vazio'             => ['', 'Informe o nome.'],
            'abaixo do mínimo'  => ['Ana', 'O nome deve ter pelo menos 4 caracteres.'],
            'acima do máximo'   => [str_repeat('a', 256), 'O nome deve ter no máximo 255 caracteres.'],
            'com número'        => ['Nome 2', 'O nome deve conter apenas letras, acentos e espaços.'],
            'e-mail'            => ['maria@example.com', 'O nome deve conter apenas letras, acentos e espaços.'],
            'separador no fim'  => ['Maria-', 'O nome deve conter apenas letras, acentos e espaços.'],
        ];
    }
}
