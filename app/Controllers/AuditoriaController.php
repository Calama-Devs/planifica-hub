<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\EventoAuditoriaModel;
use CodeIgniter\HTTP\ResponseInterface;
use DateTimeImmutable;
use Throwable;

/**
 * Página de Auditoria e os endpoints JSON que a alimentam: a consulta server-side, no formato do
 * DataTables, e os dados dos filtros. Sessão, conta ativa e `acessos.administrar` são exigidos pelas rotas.
 */
class AuditoriaController extends BaseController
{
    /** Filtros da consulta, com os mesmos nomes dos campos da interface. */
    private const FILTROS = [
        'modulo',
        'entidade_tipo',
        'acao',
        'resultado',
        'usuario',
        'data_inicial',
        'data_final',
        'descricao',
    ];

    /**
     * Exibe a interface da página de Auditoria.
     */
    public function index(): string
    {
        return view('auditoria/index', [
            'urlConsulta' => url_to('auditoria.consultar'),
            'urlFiltros'  => url_to('auditoria.filtros'),
        ]);
    }

    /**
     * Consulta paginada dos registros no formato do DataTables (`draw`, `recordsTotal`,
     * `recordsFiltered` e `data`). Parâmetros e resposta estão em docs/auditoria.md.
     */
    public function consultar(): ResponseInterface
    {
        $entrada = $this->lerParametrosDaConsulta();

        if ($entrada === null || ! $this->parametrosValidos($entrada)) {
            return $this->erroDeValidacao();
        }

        $validados = $this->validator->getValidated();
        $filtros   = $this->filtrosInformados($validados);

        if ($this->periodoInvertido($filtros)) {
            return $this->erroDeValidacao('A data inicial não pode ser posterior à data final.');
        }

        try {
            $resultado = model(EventoAuditoriaModel::class)->consultar(
                $filtros,
                (string) ($validados['ordenar_por'] ?? 'data'),
                (string) ($validados['direcao'] ?? 'desc'),
                $this->inteiroOuPadrao($validados['start'] ?? null, 0),
                $this->inteiroOuPadrao($validados['length'] ?? null, EventoAuditoriaModel::LIMITE_PADRAO),
                $this->modulosPermitidos(),
            );

            return $this->responderJson([
                'draw'            => $this->inteiroOuPadrao($validados['draw'] ?? null, 0),
                'recordsTotal'    => $resultado['total'],
                'recordsFiltered' => $resultado['filtrados'],
                'data'            => array_map($this->montarRegistro(...), $resultado['registros']),
            ]);
        } catch (Throwable $erro) {
            log_message('error', 'Falha ao consultar a auditoria ({tipo}).', ['tipo' => $erro::class]);

            return $this->erroInesperado(
                'LISTAGEM_AUDITORIA_INDISPONIVEL',
                'Não foi possível carregar os registros de auditoria. Tente novamente.',
            );
        }
    }

    /**
     * Dados para preencher os filtros: módulos com seus tipos de entidade e ações, resultados e usuários.
     */
    public function filtros(): ResponseInterface
    {
        try {
            $opcoes = model(EventoAuditoriaModel::class)->opcoesDeFiltros($this->modulosPermitidos());

            return $this->responderJson([
                'sucesso'    => true,
                'modulos'    => $this->agruparPorModulo($opcoes['combinacoes']),
                'resultados' => $this->opcoesDeResultado(),
                'usuarios'   => $opcoes['usuarios'],
            ]);
        } catch (Throwable $erro) {
            log_message('error', 'Falha ao carregar os filtros da auditoria ({tipo}).', ['tipo' => $erro::class]);

            return $this->erroInesperado(
                'FILTROS_AUDITORIA_INDISPONIVEL',
                'Não foi possível carregar os filtros da auditoria. Tente novamente.',
            );
        }
    }

    /**
     * Módulos cujos eventos o operador pode consultar. Hoje `acessos.administrar` cobre todos os módulos
     * que o Hub registra (`null`, sem restrição); sem essa permissão, a lista vazia não revela nada, mesmo
     * que a rota perca o filtro. Quando a autorização por módulo existir, é aqui que ela entra: a lista
     * vale para os registros, as contagens e as opções dos filtros, sem mudar mais nada.
     *
     * @return list<string>|null
     */
    private function modulosPermitidos(): ?array
    {
        return auth()->user()?->can('acessos.administrar') ? null : [];
    }

    /**
     * Junta os parâmetros da consulta. Devolve `null` se algum vier em formato inesperado, como uma
     * lista no lugar de um texto (`?modulo[]=x`), que não chega nem à validação.
     *
     * @return array<string, string|null>|null
     */
    private function lerParametrosDaConsulta(): ?array
    {
        $entrada = [];

        foreach (['draw', 'start', 'length', ...self::FILTROS] as $campo) {
            $valor = $this->request->getGet($campo);

            if ($valor !== null && ! is_string($valor)) {
                return null;
            }

            $entrada[$campo] = $valor === null ? null : trim($valor);
        }

        $ordenacao = $this->lerOrdenacao();

        return $ordenacao === null ? null : $entrada + $ordenacao;
    }

    /**
     * Resolve a ordenação no formato do DataTables: `order[0][column]` é o índice da coluna,
     * `columns[índice][data]` é o campo dessa coluna e `order[0][dir]` é a direção. Só a primeira regra
     * conta. Sem `order`, vale a ordenação padrão da Model (mais recentes primeiro).
     *
     * @return array{ordenar_por: string|null, direcao: string|null}|null `null` se `order` estiver malformado.
     */
    private function lerOrdenacao(): ?array
    {
        $ordem = $this->request->getGet('order');

        if ($ordem === null) {
            return ['ordenar_por' => null, 'direcao' => null];
        }

        $regra   = is_array($ordem) ? ($ordem[0] ?? null) : null;
        $colunas = $this->request->getGet('columns');
        $indice  = is_array($regra) ? ($regra['column'] ?? null) : null;
        $direcao = is_array($regra) ? ($regra['dir'] ?? null) : null;
        $coluna  = null;

        if (is_array($colunas) && is_string($indice) && ctype_digit($indice)) {
            $coluna = $colunas[$indice] ?? null;
        }

        $campo = is_array($coluna) ? ($coluna['data'] ?? null) : null;

        if (! is_string($campo) || ! is_string($direcao)) {
            return null;
        }

        return ['ordenar_por' => trim($campo), 'direcao' => trim($direcao)];
    }

    /**
     * @param array<string, string|null> $entrada
     */
    private function parametrosValidos(array $entrada): bool
    {
        return $this->validateData($entrada, $this->regrasDaConsulta($entrada['ordenar_por'] !== null));
    }

    /**
     * @return array<string, string>
     */
    private function regrasDaConsulta(bool $comOrdenacao): array
    {
        $limiteMaximo     = EventoAuditoriaModel::LIMITE_MAXIMO;
        $resultados       = implode(',', array_keys(EventoAuditoriaModel::RESULTADOS));
        $camposOrdenaveis = implode(',', array_keys(EventoAuditoriaModel::COLUNAS_ORDENAVEIS));
        $obrigatoriedade  = $comOrdenacao ? 'required' : 'permit_empty';

        return [
            'draw'          => 'permit_empty|is_natural|less_than_equal_to[999999999]',
            'start'         => 'permit_empty|is_natural|less_than_equal_to[999999999]',
            'length'        => "permit_empty|is_natural_no_zero|less_than_equal_to[{$limiteMaximo}]",
            'modulo'        => 'permit_empty|string|max_length[50]',
            'entidade_tipo' => 'permit_empty|string|max_length[50]',
            'acao'          => 'permit_empty|string|max_length[50]',
            'resultado'     => "permit_empty|in_list[{$resultados}]",
            'usuario'       => 'permit_empty|string|max_length[120]',
            'data_inicial'  => 'permit_empty|valid_date[Y-m-d]',
            'data_final'    => 'permit_empty|valid_date[Y-m-d]',
            'descricao'     => 'permit_empty|string|max_length[255]',
            'ordenar_por'   => "{$obrigatoriedade}|in_list[{$camposOrdenaveis}]",
            'direcao'       => "{$obrigatoriedade}|in_list[asc,desc]",
        ];
    }

    /**
     * @param array<string, mixed> $validados
     *
     * @return array<string, string>
     */
    private function filtrosInformados(array $validados): array
    {
        $filtros = array_intersect_key($validados, array_flip(self::FILTROS));
        $filtros = array_filter($filtros, static fn (mixed $valor): bool => $valor !== null && $valor !== '');

        return array_map('strval', $filtros);
    }

    /**
     * @param array<string, string> $filtros
     */
    private function periodoInvertido(array $filtros): bool
    {
        // Datas Y-m-d já validadas: a comparação de texto segue a ordem cronológica.
        return isset($filtros['data_inicial'], $filtros['data_final'])
            && $filtros['data_inicial'] > $filtros['data_final'];
    }

    private function inteiroOuPadrao(mixed $valor, int $padrao): int
    {
        return $valor === null || $valor === '' ? $padrao : (int) $valor;
    }

    /**
     * Apresenta um evento no formato que a interface consome. Data e hora seguem o fuso da aplicação,
     * o mesmo em que `created_at` é gravado e em que `data_inicial` e `data_final` são interpretadas.
     *
     * @param array<string, mixed> $evento
     *
     * @return array<string, mixed>
     */
    private function montarRegistro(array $evento): array
    {
        $momento   = new DateTimeImmutable((string) $evento['created_at']);
        $resultado = (string) $evento['resultado'];
        $usuario   = (string) ($evento['usuario_nome'] ?? '');

        return [
            'id'               => (int) $evento['id'],
            'data'             => $momento->format('d/m/Y'),
            'hora'             => $momento->format('H:i:s'),
            'usuario'          => $usuario !== '' ? $usuario : null,
            'modulo'           => (string) $evento['modulo'],
            'entidade_tipo'    => (string) $evento['entidade_tipo'],
            'acao'             => (string) $evento['acao'],
            'descricao'        => (string) $evento['descricao'],
            'resultado'        => $resultado,
            'resultado_rotulo' => EventoAuditoriaModel::RESULTADOS[$resultado] ?? $resultado,
        ];
    }

    /**
     * Organiza as combinações em módulo, tipos de entidade do módulo e ações de cada tipo.
     *
     * @param list<array{modulo: string, entidade_tipo: string, acao: string}> $combinacoes
     *
     * @return list<array{modulo: string, entidades: list<array{entidade_tipo: string, acoes: list<string>}>}>
     */
    private function agruparPorModulo(array $combinacoes): array
    {
        $arvore = [];

        foreach ($combinacoes as $combinacao) {
            $arvore[$combinacao['modulo']][$combinacao['entidade_tipo']][] = $combinacao['acao'];
        }

        $modulos = [];

        foreach ($arvore as $modulo => $entidades) {
            $lista = [];

            foreach ($entidades as $entidade => $acoes) {
                $lista[] = ['entidade_tipo' => (string) $entidade, 'acoes' => $acoes];
            }

            $modulos[] = ['modulo' => (string) $modulo, 'entidades' => $lista];
        }

        return $modulos;
    }

    /**
     * @return list<array{resultado: string, rotulo: string}>
     */
    private function opcoesDeResultado(): array
    {
        $opcoes = [];

        foreach (EventoAuditoriaModel::RESULTADOS as $resultado => $rotulo) {
            $opcoes[] = ['resultado' => $resultado, 'rotulo' => $rotulo];
        }

        return $opcoes;
    }

    /**
     * @param array<string, mixed> $dados
     */
    private function responderJson(array $dados, int $status = 200): ResponseInterface
    {
        // Explícito de propósito: o CodeIgniter já envia `no-store` por padrão, mas dado de auditoria nunca deve
        // ir para o cache do navegador nem de intermediários, mesmo que esse padrão mude.
        return $this->response
            ->setStatusCode($status)
            ->setHeader('Cache-Control', 'no-store')
            ->setJSON($dados);
    }

    private function erroDeValidacao(string $mensagem = 'Parâmetros de consulta inválidos.'): ResponseInterface
    {
        return $this->responderJson([
            'sucesso'  => false,
            'tipo'     => 'validacao',
            'codigo'   => 'LISTAGEM_AUDITORIA_INVALIDA',
            'mensagem' => $mensagem,
        ], 422);
    }

    private function erroInesperado(string $codigo, string $mensagem): ResponseInterface
    {
        return $this->responderJson([
            'sucesso'  => false,
            'tipo'     => 'inesperado',
            'codigo'   => $codigo,
            'mensagem' => $mensagem,
        ], 500);
    }
}
