<?php

declare(strict_types=1);

namespace Tests\Support\Traits;

/**
 * Eventos de auditoria fictícios para os testes da consulta. Entram direto pelo Query Builder, sem passar
 * pela Model, para poder fixar `created_at`. A classe de teste precisa usar também `DatabaseTestTrait`
 * e `CriaContasTrait`.
 */
trait RegistraEventosTrait
{
    /**
     * @param array<string, mixed> $sobrescritas
     *
     * @return array<string, mixed>
     */
    private function linhaDeEvento(array $sobrescritas = []): array
    {
        return array_replace([
            'modulo'        => 'contas',
            'usuario_id'    => null,
            'acao'          => 'alterar_nome_conta',
            'entidade_tipo' => 'conta',
            'entidade_id'   => '1',
            'descricao'     => 'Nome da conta alterado.',
            'resultado'     => 'concluida',
            'created_at'    => '2026-12-10 12:00:00',
        ], $sobrescritas);
    }

    /**
     * @param array<string, mixed> $sobrescritas
     *
     * @return int Identificador do evento gravado.
     */
    private function registrarEvento(array $sobrescritas = []): int
    {
        $this->db->table('eventos_auditoria')->insert($this->linhaDeEvento($sobrescritas));

        return (int) $this->db->insertID();
    }

    /**
     * Atalho para os testes que só se importam com a relação entre módulo, tipo de entidade e ação.
     *
     * @return int Identificador do evento gravado.
     */
    private function registrarCombinacao(
        string $modulo,
        string $entidadeTipo,
        string $acao,
        ?int $usuarioId,
        string $resultado = 'concluida',
    ): int {
        return $this->registrarEvento([
            'modulo'        => $modulo,
            'entidade_tipo' => $entidadeTipo,
            'acao'          => $acao,
            'usuario_id'    => $usuarioId,
            'resultado'     => $resultado,
        ]);
    }

    /**
     * Quatro eventos em que cada coluna ordenável coloca os eventos numa sequência diferente: uma coluna
     * trocada na ordenação mudaria o resultado. Posições na ordem de criação (1 a 4), em ordem crescente:
     * data 1234 · usuário 2413 · módulo 3241 · tipo de entidade 3142 · ação 1342 · resultado 4231
     * (o resultado tem empate: dois "concluida", desempatados do mais recente ao mais antigo).
     *
     * @return array<int, int> Identificador de cada evento, indexado pela posição.
     */
    private function registrarQuatroEventosComPosicoesDistintas(): array
    {
        $carla  = $this->criarUsuarioComNome('carla.dias', 'Carla Dias');
        $ana    = $this->criarUsuarioComNome('ana.lima', 'Ana Lima');
        $daniel = $this->criarUsuarioComNome('daniel.reis', 'Daniel Reis');
        $bruno  = $this->criarUsuarioComNome('bruno.costa', 'Bruno Costa');

        // Posição => [usuário, módulo, tipo de entidade, ação, resultado]; o dia é a própria posição.
        $especificacoes = [
            1 => [$carla, 'gama', 'b', 'acao_a', 'recusada'],
            2 => [$ana, 'beta', 'd', 'acao_d', 'concluida'],
            3 => [$daniel, 'alfa', 'a', 'acao_b', 'erro'],
            4 => [$bruno, 'delta', 'c', 'acao_c', 'concluida'],
        ];
        $ids = [];

        foreach ($especificacoes as $posicao => [$usuarioId, $modulo, $entidadeTipo, $acao, $resultado]) {
            $ids[$posicao] = $this->registrarEvento([
                'created_at'    => sprintf('2026-12-%02d 10:00:00', $posicao),
                'usuario_id'    => $usuarioId,
                'modulo'        => $modulo,
                'entidade_tipo' => $entidadeTipo,
                'acao'          => $acao,
                'resultado'     => $resultado,
            ]);
        }

        return $ids;
    }

    /**
     * @return int Identificador da conta, com o nome de exibição informado (`null` deixa o campo vazio).
     */
    private function criarUsuarioComNome(string $username, ?string $nomeCompleto): int
    {
        $conta = $this->criarConta($username);
        $this->db->table('users')->where('id', $conta->id)->update(['nome_completo' => $nomeCompleto]);

        return (int) $conta->id;
    }
}
