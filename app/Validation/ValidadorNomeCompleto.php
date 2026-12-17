<?php

declare(strict_types=1);

namespace App\Validation;

/**
 * Regras únicas do nome de exibição da conta, compartilhadas pelo Meu Perfil e pela administração de contas.
 */
class ValidadorNomeCompleto
{
    public const COMPRIMENTO_MINIMO = 4;

    public const COMPRIMENTO_MAXIMO = 255;

    private const PADRAO_CARACTERES = '/\A[\p{L}\p{M}]+(?:[ \'\x{2019}-][\p{L}\p{M}]+)*\z/u';

    /**
     * Remove espaços nas pontas e reduz os repetidos entre as palavras, para não recusar um nome válido por digitação.
     */
    public function normalizar(string $nome): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $nome));
    }

    /**
     * Retorna a mensagem do primeiro erro encontrado no nome já normalizado, ou null quando ele é válido.
     */
    public function obterErro(string $nome): ?string
    {
        if ($nome === '') {
            return 'Informe o nome.';
        }

        if (mb_strlen($nome) < self::COMPRIMENTO_MINIMO) {
            return 'O nome deve ter pelo menos ' . self::COMPRIMENTO_MINIMO . ' caracteres.';
        }

        if (mb_strlen($nome) > self::COMPRIMENTO_MAXIMO) {
            return 'O nome deve ter no máximo ' . self::COMPRIMENTO_MAXIMO . ' caracteres.';
        }

        if (preg_match(self::PADRAO_CARACTERES, $nome) !== 1) {
            return 'O nome deve conter apenas letras, acentos e espaços.';
        }

        return null;
    }

    public function validar(string $nome): bool
    {
        return $this->obterErro($nome) === null;
    }
}
