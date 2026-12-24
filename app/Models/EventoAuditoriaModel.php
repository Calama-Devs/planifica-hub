<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Model;

class EventoAuditoriaModel extends Model
{
    protected $table            = 'eventos_auditoria';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $protectFields    = true;
    protected $allowedFields    = [
        'modulo',
        'usuario_id',
        'acao',
        'entidade_tipo',
        'entidade_id',
        'descricao',
        'resultado',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = '';
    protected $deletedField  = '';

    protected $validationRules = [
        'modulo'        => 'required|string|max_length[50]',
        'usuario_id'    => 'permit_empty|is_natural_no_zero',
        'acao'          => 'required|string|max_length[50]',
        'entidade_tipo' => 'required|string|max_length[50]',
        'entidade_id'   => 'permit_empty|string|max_length[100]',
        'descricao'     => 'required|string',
        'resultado'     => 'required|string|max_length[20]|in_list[concluida,recusada,erro]',
    ];

    /** Colunas aceitas na ordenação da consulta; a chave vem da interface e nunca vai direto ao SQL. */
    private const COLUNAS_ORDENACAO = [
        'data'          => 'ea.created_at',
        'usuario'       => 'u.nome_completo',
        'modulo'        => 'ea.modulo',
        'entidade_tipo' => 'ea.entidade_tipo',
        'acao'          => 'ea.acao',
        'resultado'     => 'ea.resultado',
    ];

    /** Campos com lista de valores distintos para os filtros da tela. */
    private const CAMPOS_DISTINTOS = ['modulo', 'entidade_tipo', 'acao', 'resultado'];

    /**
     * Conta os eventos que atendem aos filtros.
     *
     * @param array<string, string> $filtros
     */
    public function contarFiltrados(array $filtros): int
    {
        return $this->consultaComFiltros($filtros)->countAllResults();
    }

    /**
     * Lista os eventos filtrados com o nome do responsável, já ordenados e paginados.
     *
     * @param array<string, string> $filtros
     *
     * @return list<array<string, mixed>>
     */
    public function listarFiltrados(array $filtros, string $ordenar, string $direcao, int $limite, int $inicio): array
    {
        $coluna  = self::COLUNAS_ORDENACAO[$ordenar] ?? self::COLUNAS_ORDENACAO['data'];
        $direcao = $direcao === 'asc' ? 'ASC' : 'DESC';

        return $this->consultaComFiltros($filtros)
            ->select('ea.id, ea.created_at, ea.modulo, ea.acao, ea.entidade_tipo, ea.descricao, ea.resultado')
            ->select('ea.usuario_id, u.nome_completo, u.username')
            ->orderBy($coluna, $direcao)
            ->orderBy('ea.id', $direcao)
            ->limit($limite, $inicio)
            ->get()
            ->getResultArray();
    }

    /**
     * Valores distintos já registrados em um campo do evento, em ordem alfabética.
     *
     * @return list<string>
     */
    public function listarValoresDistintos(string $campo): array
    {
        if (! in_array($campo, self::CAMPOS_DISTINTOS, true)) {
            return [];
        }

        $linhas = $this->db->table($this->table)
            ->distinct()
            ->select($campo)
            ->orderBy($campo, 'ASC')
            ->get()
            ->getResultArray();

        return array_values(array_map(static fn (array $linha): string => (string) $linha[$campo], $linhas));
    }

    /**
     * Responsáveis que possuem eventos registrados, para sugerir no filtro de usuário.
     *
     * @return list<array{nome_completo: string|null, username: string|null}>
     */
    public function listarResponsaveis(): array
    {
        /** @var list<array{nome_completo: string|null, username: string|null}> $linhas */
        $linhas = $this->db->table('users u')
            ->select('u.nome_completo, u.username')
            ->whereIn('u.id', $this->db->table($this->table)->select('usuario_id')->where('usuario_id IS NOT NULL'))
            ->orderBy('u.nome_completo', 'ASC')
            ->orderBy('u.username', 'ASC')
            ->get()
            ->getResultArray();

        return $linhas;
    }

    /**
     * Monta a consulta base com o responsável e os filtros já validados pelo Service.
     *
     * @param array<string, string> $filtros
     */
    private function consultaComFiltros(array $filtros): BaseBuilder
    {
        $consulta = $this->db->table($this->table . ' ea')
            ->join('users u', 'u.id = ea.usuario_id', 'left');

        foreach (['modulo', 'entidade_tipo', 'acao', 'resultado'] as $campo) {
            if (($filtros[$campo] ?? '') !== '') {
                $consulta->where('ea.' . $campo, $filtros[$campo]);
            }
        }

        if (($filtros['usuario'] ?? '') !== '') {
            $usuario = $this->escaparCuringas($filtros['usuario']);
            $consulta->groupStart()
                ->like('u.nome_completo', $usuario, 'both', null, true)
                ->orLike('u.username', $usuario, 'both', null, true)
                ->groupEnd();
        }

        if (($filtros['descricao'] ?? '') !== '') {
            $consulta->like('ea.descricao', $this->escaparCuringas($filtros['descricao']), 'both', null, true);
        }

        if (($filtros['data_inicial'] ?? '') !== '') {
            $consulta->where('ea.created_at >=', $filtros['data_inicial'] . ' 00:00:00');
        }

        if (($filtros['data_final'] ?? '') !== '') {
            $consulta->where('ea.created_at <=', $filtros['data_final'] . ' 23:59:59');
        }

        return $consulta;
    }

    /**
     * O Query Builder não escapa `%` e `_` no valor do LIKE: sem isso, o termo digitado viraria curinga.
     */
    private function escaparCuringas(string $termo): string
    {
        $escape = $this->db->likeEscapeChar;

        return str_replace([$escape, '%', '_'], [$escape . $escape, $escape . '%', $escape . '_'], $termo);
    }
}
