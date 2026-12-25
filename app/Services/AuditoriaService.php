<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\EventoAuditoriaModel;
use CodeIgniter\Shield\Entities\User;
use DateTimeImmutable;
use RuntimeException;

class AuditoriaService
{
    /** Permissão exigida pela rota da tela de Auditoria, conferida de novo na consulta. */
    public const PERMISSAO_CONSULTA = 'acessos.administrar';

    /** @var list<int> */
    public const ITENS_POR_PAGINA = [10, 25, 50, 100];

    public const ITENS_POR_PAGINA_PADRAO = 25;

    /** @var array<string, string> */
    public const ROTULOS_RESULTADO = [
        'concluida' => 'Concluída',
        'recusada'  => 'Recusada',
        'erro'      => 'Erro',
    ];

    /** @var list<string> */
    private const CAMPOS_FILTRO = [
        'modulo',
        'entidade_tipo',
        'acao',
        'resultado',
        'usuario',
        'descricao',
        'data_inicial',
        'data_final',
    ];

    private EventoAuditoriaModel $eventos;

    public function __construct(?EventoAuditoriaModel $eventos = null)
    {
        $this->eventos = $eventos ?? new EventoAuditoriaModel();
    }

    public function registrar(array $evento): void
    {
        $evento['usuario_id'] = auth()->id();

        if ($this->eventos->insert($evento) === false) {
            throw new RuntimeException('O evento de auditoria não foi gravado.');
        }
    }

    public function registrarVarios(array $eventos): void
    {
        if ($eventos === []) {
            return;
        }

        $usuarioId = auth()->id();
        $eventos   = array_map(
            static function (array $evento) use ($usuarioId): array {
                $evento['usuario_id'] = $usuarioId;
                return $evento;
            },
            $eventos,
        );

        if ($this->eventos->insertBatch($eventos) === false) {
            throw new RuntimeException('Os eventos de auditoria não foram gravados.');
        }
    }

    /**
     * Lista os eventos de auditoria com filtros, ordenação e paginação feitos no servidor.
     *
     * @param array<string, mixed> $filtros Entrada já validada pelo Controller.
     *
     * @return array<string, mixed>
     */
    public function listarEventos(
        ?User $operador,
        array $filtros,
        int $pagina = 1,
        int $porPagina = self::ITENS_POR_PAGINA_PADRAO,
        string $ordenar = 'data',
        string $direcao = 'desc',
    ): array {
        if (! $this->podeConsultar($operador)) {
            return $this->respostaSemPermissao();
        }

        $filtros = $this->normalizarFiltros($filtros);

        if (
            $filtros['data_inicial'] !== '' && $filtros['data_final'] !== ''
            && $filtros['data_final'] < $filtros['data_inicial']
        ) {
            return [
                'sucesso'  => false,
                'tipo'     => 'validacao',
                'codigo'   => 'AUDITORIA_PERIODO_INVALIDO',
                'mensagem' => 'A data final deve ser igual ou posterior à data inicial.',
            ];
        }

        $porPagina    = in_array($porPagina, self::ITENS_POR_PAGINA, true) ? $porPagina : self::ITENS_POR_PAGINA_PADRAO;
        $total        = $this->eventos->contarFiltrados($filtros);
        $totalPaginas = max(1, (int) ceil($total / $porPagina));
        $pagina       = min(max(1, $pagina), $totalPaginas);
        $inicio       = ($pagina - 1) * $porPagina;
        $linhas       = $total === 0
            ? []
            : $this->eventos->listarFiltrados($filtros, $ordenar, $direcao, $porPagina, $inicio);

        return [
            'sucesso'   => true,
            'tipo'      => 'sucesso',
            'codigo'    => 'AUDITORIA_CONSULTA_OK',
            'mensagem'  => 'Eventos de auditoria listados com sucesso.',
            'registros' => array_map(fn (array $linha): array => $this->formatarEvento($linha), $linhas),
            'paginacao' => [
                'pagina_atual'    => $pagina,
                'total_paginas'   => $totalPaginas,
                'total_registros' => $total,
                'por_pagina'      => $porPagina,
                'inicio'          => $total === 0 ? 0 : $inicio + 1,
                'fim'             => $inicio + count($linhas),
            ],
        ];
    }

    /**
     * Opções dos filtros da tela, montadas com os valores já registrados na auditoria.
     *
     * @return array<string, mixed>
     */
    public function listarOpcoesFiltros(?User $operador): array
    {
        if (! $this->podeConsultar($operador)) {
            return $this->respostaSemPermissao();
        }

        $resultados = [];
        foreach (self::ROTULOS_RESULTADO as $valor => $rotulo) {
            $resultados[] = ['valor' => $valor, 'rotulo' => $rotulo];
        }

        return [
            'sucesso'  => true,
            'tipo'     => 'sucesso',
            'codigo'   => 'AUDITORIA_OPCOES_OK',
            'mensagem' => 'Opções de filtro carregadas.',
            'opcoes'   => [
                'modulos'    => $this->montarOpcoes($this->eventos->listarValoresDistintos('modulo')),
                'entidades'  => $this->montarOpcoes($this->eventos->listarValoresDistintos('entidade_tipo')),
                'acoes'      => $this->montarOpcoes($this->eventos->listarValoresDistintos('acao')),
                'resultados' => $resultados,
                'usuarios'   => $this->listarNomesResponsaveis(),
            ],
        ];
    }

    /**
     * Converte um identificador técnico (`alterar_nome_conta`) em rótulo legível (`Alterar nome conta`).
     */
    public function rotularIdentificador(string $identificador): string
    {
        $texto = trim(str_replace('_', ' ', $identificador));

        return $texto === '' ? '-' : mb_strtoupper(mb_substr($texto, 0, 1)) . mb_substr($texto, 1);
    }

    private function podeConsultar(?User $operador): bool
    {
        return $operador !== null
            && $operador->active
            && ! $operador->isBanned()
            && $operador->can(self::PERMISSAO_CONSULTA);
    }

    /**
     * @return array{sucesso: false, tipo: 'permissao', codigo: string, mensagem: string}
     */
    private function respostaSemPermissao(): array
    {
        return [
            'sucesso'  => false,
            'tipo'     => 'permissao',
            'codigo'   => 'AUDITORIA_SEM_PERMISSAO',
            'mensagem' => 'Sem permissão para consultar a auditoria.',
        ];
    }

    /**
     * Mantém só os filtros conhecidos, como texto sem espaços nas pontas.
     *
     * @param array<string, mixed> $filtros
     *
     * @return array<string, string>
     */
    private function normalizarFiltros(array $filtros): array
    {
        $normalizados = [];

        foreach (self::CAMPOS_FILTRO as $campo) {
            $valor                 = $filtros[$campo] ?? '';
            $normalizados[$campo] = is_string($valor) ? trim($valor) : '';
        }

        return $normalizados;
    }

    /**
     * @param array<string, mixed> $linha
     *
     * @return array<string, string>
     */
    private function formatarEvento(array $linha): array
    {
        $ocorridoEm = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string) ($linha['created_at'] ?? ''));
        $resultado  = (string) ($linha['resultado'] ?? '');

        return [
            'data'             => $ocorridoEm !== false ? $ocorridoEm->format('d/m/Y') : '-',
            'hora'             => $ocorridoEm !== false ? $ocorridoEm->format('H:i:s') : '',
            'usuario'          => $this->nomeResponsavel($linha),
            'modulo'           => $this->rotularIdentificador((string) ($linha['modulo'] ?? '')),
            'entidade_tipo'    => $this->rotularIdentificador((string) ($linha['entidade_tipo'] ?? '')),
            'acao'             => $this->rotularIdentificador((string) ($linha['acao'] ?? '')),
            'descricao'        => (string) ($linha['descricao'] ?? ''),
            'resultado'        => $resultado,
            'resultado_rotulo' => self::ROTULOS_RESULTADO[$resultado] ?? $this->rotularIdentificador($resultado),
        ];
    }

    /**
     * Eventos sem responsável são de processos automáticos.
     *
     * @param array<string, mixed> $linha
     */
    private function nomeResponsavel(array $linha): string
    {
        if (($linha['usuario_id'] ?? null) === null) {
            return 'Sistema';
        }

        $nome = trim((string) ($linha['nome_completo'] ?? ''));
        if ($nome === '') {
            $nome = trim((string) ($linha['username'] ?? ''));
        }

        return $nome !== '' ? $nome : 'Usuário #' . (string) $linha['usuario_id'];
    }

    /**
     * @param list<string> $valores
     *
     * @return list<array{valor: string, rotulo: string}>
     */
    private function montarOpcoes(array $valores): array
    {
        return array_map(
            fn (string $valor): array => ['valor' => $valor, 'rotulo' => $this->rotularIdentificador($valor)],
            $valores,
        );
    }

    /**
     * @return list<string>
     */
    private function listarNomesResponsaveis(): array
    {
        $nomes = [];

        foreach ($this->eventos->listarResponsaveis() as $responsavel) {
            $nome = trim((string) ($responsavel['nome_completo'] ?? ''));
            if ($nome === '') {
                $nome = trim((string) ($responsavel['username'] ?? ''));
            }
            if ($nome !== '') {
                $nomes[$nome] = $nome;
            }
        }

        return array_values($nomes);
    }
}
