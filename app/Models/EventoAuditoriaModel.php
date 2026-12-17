<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Model;
use DateTimeImmutable;
use InvalidArgumentException;

class EventoAuditoriaModel extends Model
{
    /** Eventos por página quando a consulta não informa a quantidade. */
    public const LIMITE_PADRAO = 25;

    /** Máximo de eventos devolvidos por requisição à consulta. */
    public const LIMITE_MAXIMO = 100;

    /** Resultados possíveis de um evento e o rótulo mostrado na consulta. */
    public const RESULTADOS = [
        'concluida' => 'Concluída',
        'recusada'  => 'Recusada',
        'erro'      => 'Erro',
    ];

    /**
     * Campos que a consulta aceita para ordenação (nome na consulta => expressão SQL).
     * A expressão sai sempre desta lista: nada vindo da requisição é usado como coluna do ORDER BY.
     */
    public const COLUNAS_ORDENAVEIS = [
        'data'          => 'e.created_at',
        'usuario'       => 'usuario_nome',
        'modulo'        => 'e.modulo',
        'entidade_tipo' => 'e.entidade_tipo',
        'acao'          => 'e.acao',
        'resultado'     => 'e.resultado',
    ];

    /** Nome exibido do responsável: o nome completo ou, na falta dele, o `username` do Shield. */
    private const NOME_DO_USUARIO = "COALESCE(NULLIF(u.nome_completo, ''), u.username)";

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

    /**
     * Consulta paginada dos eventos, com filtros combináveis (todos precisam valer) e ordenação.
     *
     * O escopo por módulo vale para o total, o total filtrado e a página: quando o acesso passar a ser
     * restrito por módulo, basta informar `$modulosPermitidos`, sem alterar a consulta.
     *
     * @param array<string, string> $filtros Chaves aceitas: modulo, entidade_tipo, acao, resultado,
     *                                       usuario (parte do nome), data_inicial e data_final (Y-m-d,
     *                                       inclusivas) e descricao (trecho). Valores vazios são ignorados.
     * @param string                $ordenarPor Chave de {@see self::COLUNAS_ORDENAVEIS}.
     * @param string                $direcao `asc` ou `desc`. Os empates seguem do mais recente ao mais antigo.
     * @param list<string>|null     $modulosPermitidos `null` não restringe; lista vazia não devolve nada.
     *
     * @return array{total: int, filtrados: int, registros: list<array<string, mixed>>}
     */
    public function consultar(
        array $filtros = [],
        string $ordenarPor = 'data',
        string $direcao = 'desc',
        int $inicio = 0,
        int $limite = self::LIMITE_PADRAO,
        ?array $modulosPermitidos = null,
    ): array {
        $sentido = strtoupper($direcao);

        if (! isset(self::COLUNAS_ORDENAVEIS[$ordenarPor]) || ! in_array($sentido, ['ASC', 'DESC'], true)) {
            throw new InvalidArgumentException('Ordenação inválida para a consulta de auditoria.');
        }

        $filtros   = array_filter($filtros, static fn (string $valor): bool => $valor !== '');
        $total     = $this->contar([], $modulosPermitidos);
        $filtrados = $filtros === [] ? $total : $this->contar($filtros, $modulosPermitidos);
        $inicio    = max(0, $inicio);
        $registros = [];

        // Início além do último registro: não há página a buscar, então não varre o índice à toa.
        if ($inicio < $filtrados) {
            $consulta = $this->consultaBase($filtros, $modulosPermitidos, true)
                ->select('e.id, e.modulo, e.acao, e.entidade_tipo, e.descricao, e.resultado, e.created_at')
                ->select(self::NOME_DO_USUARIO . ' AS usuario_nome', false);
            $this->ordenar($consulta, $ordenarPor, $sentido);

            $registros = $consulta
                ->limit(min(max(1, $limite), self::LIMITE_MAXIMO), $inicio)
                ->get()
                ->getResultArray();
        }

        return ['total' => $total, 'filtrados' => $filtrados, 'registros' => $registros];
    }

    /**
     * Dados para preencher os filtros: as combinações módulo, tipo de entidade e ação que existem na
     * auditoria (a relação entre os três) e os nomes dos usuários que aparecem nela.
     *
     * @param list<string>|null $modulosPermitidos Mesmo escopo de {@see self::consultar()}.
     *
     * @return array{
     *     combinacoes: list<array{modulo: string, entidade_tipo: string, acao: string}>,
     *     usuarios: list<string>
     * }
     */
    public function opcoesDeFiltros(?array $modulosPermitidos = null): array
    {
        return [
            'combinacoes' => $this->combinacoesExistentes($modulosPermitidos),
            'usuarios'    => $this->nomesDosUsuariosComEventos($modulosPermitidos),
        ];
    }

    /**
     * @param list<string>|null $modulosPermitidos
     *
     * @return list<array{modulo: string, entidade_tipo: string, acao: string}>
     */
    private function combinacoesExistentes(?array $modulosPermitidos): array
    {
        $consulta = $this->db->table($this->table . ' e')
            ->select('e.modulo, e.entidade_tipo, e.acao')
            ->distinct()
            ->orderBy('e.modulo')
            ->orderBy('e.entidade_tipo')
            ->orderBy('e.acao');
        $this->aplicarEscopo($consulta, $modulosPermitidos);

        return $consulta->get()->getResultArray();
    }

    /**
     * Parte de `users`, que é pequena, e confere cada um com um índice de `eventos_auditoria`, em vez de
     * varrer todos os eventos atrás de usuários repetidos.
     *
     * @param list<string>|null $modulosPermitidos
     *
     * @return list<string>
     */
    private function nomesDosUsuariosComEventos(?array $modulosPermitidos): array
    {
        $consulta = $this->db->table('users u')
            ->select(self::NOME_DO_USUARIO . ' AS nome', false)
            ->distinct()
            ->whereIn('u.id', function (BaseBuilder $subconsulta) use ($modulosPermitidos): BaseBuilder {
                $subconsulta->select('e.usuario_id')->from($this->table . ' e');
                $this->aplicarEscopo($subconsulta, $modulosPermitidos);

                return $subconsulta;
            })
            ->orderBy('nome');

        $nomes = array_column($consulta->get()->getResultArray(), 'nome');

        return array_values(array_filter($nomes, static fn (mixed $nome): bool => (string) $nome !== ''));
    }

    /**
     * @param array<string, string> $filtros
     * @param list<string>|null     $modulosPermitidos
     */
    private function contar(array $filtros, ?array $modulosPermitidos): int
    {
        // O nome do usuário só é necessário na contagem quando ele faz parte do filtro.
        return (int) $this->consultaBase($filtros, $modulosPermitidos, isset($filtros['usuario']))
            ->countAllResults();
    }

    /**
     * @param array<string, string> $filtros
     * @param list<string>|null     $modulosPermitidos
     */
    private function consultaBase(array $filtros, ?array $modulosPermitidos, bool $comUsuario): BaseBuilder
    {
        // Apelidos explícitos: valem com ou sem prefixo de tabelas e nas expressões SQL escritas à mão.
        // O CodeIgniter guarda os apelidos na conexão e os limpa a cada execução: monte uma consulta e
        // execute-a antes de montar a próxima, senão a segunda perde o apelido e a tabela ganha o prefixo.
        $consulta = $this->db->table($this->table . ' e');

        if ($comUsuario) {
            // LEFT JOIN: evento sem usuário (processo automático) continua na consulta.
            $consulta->join('users u', 'u.id = e.usuario_id', 'left');
        }

        $this->aplicarEscopo($consulta, $modulosPermitidos);
        $this->aplicarFiltros($consulta, $filtros);

        return $consulta;
    }

    /**
     * @param list<string>|null $modulosPermitidos
     */
    private function aplicarEscopo(BaseBuilder $consulta, ?array $modulosPermitidos): void
    {
        if ($modulosPermitidos === null) {
            return;
        }

        if ($modulosPermitidos === []) {
            // `IN ()` não é SQL válido em todos os bancos; sem módulos permitidos, nada é visível.
            $consulta->where('1 = 0', null, false);

            return;
        }

        $consulta->whereIn('e.modulo', $modulosPermitidos);
    }

    /**
     * @param array<string, string> $filtros
     */
    private function aplicarFiltros(BaseBuilder $consulta, array $filtros): void
    {
        foreach (['modulo', 'entidade_tipo', 'acao', 'resultado'] as $campo) {
            if (isset($filtros[$campo])) {
                $consulta->where('e.' . $campo, $filtros[$campo]);
            }
        }

        if (isset($filtros['usuario'])) {
            $trecho = $this->trechoLiteral($filtros['usuario']);

            $consulta->groupStart()
                ->like('u.nome_completo', $trecho)
                ->orLike('u.username', $trecho)
                ->groupEnd();
        }

        if (isset($filtros['descricao'])) {
            $consulta->like('e.descricao', $this->trechoLiteral($filtros['descricao']));
        }

        // Dia inclusivo nas duas pontas, sem função sobre a coluna para o índice de created_at valer.
        if (isset($filtros['data_inicial'])) {
            $consulta->where('e.created_at >=', $this->inicioDoDia($filtros['data_inicial']));
        }

        if (isset($filtros['data_final'])) {
            $consulta->where('e.created_at <', $this->inicioDoDia($filtros['data_final'], '+1 day'));
        }
    }

    private function ordenar(BaseBuilder $consulta, string $campo, string $sentido): void
    {
        $consulta->orderBy(self::COLUNAS_ORDENAVEIS[$campo], $sentido);

        // Desempate estável: sem ele, uma página poderia repetir ou pular eventos de mesmo valor.
        if ($campo !== 'data') {
            $consulta->orderBy('e.created_at', 'DESC');
        }

        $consulta->orderBy('e.id', $campo === 'data' ? $sentido : 'DESC');
    }

    /**
     * Faz o texto digitado valer como está no LIKE: `%`, `_` e o próprio caractere de escape deixam de ser
     * curingas. O `like()` do CodeIgniter não faz isso, só acrescenta o `ESCAPE` correspondente; as aspas
     * ficam por conta do bind, então aqui só entram os curingas.
     */
    private function trechoLiteral(string $texto): string
    {
        $escape = $this->db->likeEscapeChar;

        return str_replace([$escape, '%', '_'], [$escape . $escape, $escape . '%', $escape . '_'], $texto);
    }

    private function inicioDoDia(string $data, string $deslocamento = '+0 day'): string
    {
        $dia = DateTimeImmutable::createFromFormat('!Y-m-d', $data);

        if ($dia === false || $dia->format('Y-m-d') !== $data) {
            throw new InvalidArgumentException('Data inválida para a consulta de auditoria.');
        }

        return $dia->modify($deslocamento)->format('Y-m-d') . ' 00:00:00';
    }
}
