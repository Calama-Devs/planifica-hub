<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\EventoAuditoriaModel;
use CodeIgniter\Config\Factories;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Test\AuthenticationTesting;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestLogger;
use CodeIgniter\Test\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Traits\CriaContasTrait;
use Tests\Support\Traits\RegistraEventosTrait;

/**
 * Página de Auditoria e os endpoints JSON de consulta e de filtros: acesso, formato do DataTables,
 * paginação, filtros, ordenação, validação dos parâmetros e falhas inesperadas.
 */
final class AuditoriaConsultaTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use AuthenticationTesting;
    use CriaContasTrait;
    use RegistraEventosTrait;

    private const ENDERECOS = ['admin/auditoria', 'admin/auditoria/consultar', 'admin/auditoria/filtros'];

    protected $namespace = [
        'CodeIgniter\Shield',
        'CodeIgniter\Settings',
        'App',
    ];

    protected function setUp(): void
    {
        $this->resetServices();
        parent::setUp();
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        Factories::reset('models');
        // A migration da auditoria bloqueia o rollback enquanto houver eventos gravados.
        $this->db->table('eventos_auditoria')->emptyTable();

        parent::tearDown();
    }

    public function testVisitanteEhRedirecionadoParaOLoginEmTodosOsEnderecos(): void
    {
        foreach (self::ENDERECOS as $endereco) {
            $this->get($endereco)->assertRedirectTo(site_url('login'));
        }
    }

    public function testQuemNaoTemAcessosAdministrarNaoRecebeDadosDaAuditoria(): void
    {
        $this->registrarEvento(['descricao' => 'DESCRICAO-RESERVADA']);
        $contas = [
            $this->criarConta('conta.comum', 'user'),
            $this->criarConta('so.consulta', 'user', ['contas.consultar', 'grupos.consultar']),
        ];

        foreach ($contas as $conta) {
            foreach (self::ENDERECOS as $endereco) {
                $resposta = $this->actingAs($conta)->get($endereco);

                $resposta->assertRedirect();
                $resposta->assertDontSee('DESCRICAO-RESERVADA');
            }
        }
    }

    public function testPermissaoDiretaEGruposAdministrativosLiberamAPaginaEOsDoisEndpoints(): void
    {
        $contas = [
            $this->criarConta('permissao.direta', 'user', ['acessos.administrar']),
            $this->criarConta('grupo.admin', 'admin'),
            $this->criarConta('grupo.superadmin', 'superadmin'),
        ];

        foreach ($contas as $conta) {
            foreach (self::ENDERECOS as $endereco) {
                $this->actingAs($conta)->get($endereco)->assertOK();
            }
        }
    }

    public function testPaginaDeAuditoriaRecebeOsEnderecosDaConsultaEDosFiltros(): void
    {
        $resposta = $this->actingAs($this->superadmin())->get('admin/auditoria');

        $resposta->assertOK();
        // O atributo sai com `esc(..., 'attr')`, que codifica `:` e `/`: decodifica antes de comparar.
        $html = html_entity_decode((string) $resposta->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $this->assertStringContainsString('data-url-consulta="' . url_to('auditoria.consultar') . '"', $html);
        $this->assertStringContainsString('data-url-filtros="' . url_to('auditoria.filtros') . '"', $html);
    }

    public function testRespondeNoFormatoDoDataTablesComOsCamposDeCadaColuna(): void
    {
        $maria = $this->criarUsuarioComNome('maria.souza', 'Maria Souza');
        $id    = $this->registrarEvento([
            'usuario_id'    => $maria,
            'modulo'        => 'contas',
            'entidade_tipo' => 'conta',
            'acao'          => 'desativar_conta',
            'descricao'     => 'Desativação recusada: a conta é a única do grupo.',
            'resultado'     => 'recusada',
            'created_at'    => '2026-12-16 18:32:10',
        ]);

        $resposta = $this->consultar($this->superadmin(), 'draw=7');

        $resposta->assertOK();
        $json = $this->json($resposta);
        $this->assertSame(['draw', 'recordsTotal', 'recordsFiltered', 'data'], array_keys($json));
        $this->assertSame(7, $json['draw']);
        $this->assertSame([1, 1], [$json['recordsTotal'], $json['recordsFiltered']]);
        $this->assertSame([
            [
                'id'               => $id,
                'data'             => '16/12/2026',
                'hora'             => '18:32:10',
                'usuario'          => 'Maria Souza',
                'modulo'           => 'contas',
                'entidade_tipo'    => 'conta',
                'acao'             => 'desativar_conta',
                'descricao'        => 'Desativação recusada: a conta é a única do grupo.',
                'resultado'        => 'recusada',
                'resultado_rotulo' => 'Recusada',
            ],
        ], $json['data']);
        $this->assertStringContainsString('application/json', $resposta->response()->getHeaderLine('Content-Type'));
        $this->assertStringContainsString('no-store', $resposta->response()->getHeaderLine('Cache-Control'));
    }

    public function testUsuarioNuloParaProcessoAutomaticoEUsernameQuandoNaoHaNomeCompleto(): void
    {
        $semNome = $this->criarUsuarioComNome('conta.sem.nome', null);
        $this->registrarEvento(['usuario_id' => $semNome, 'created_at' => '2026-12-02 10:00:00']);
        $this->registrarEvento(['usuario_id' => null, 'created_at' => '2026-12-01 10:00:00']);

        $json = $this->json($this->consultar($this->superadmin()));

        $this->assertSame(['conta.sem.nome', null], array_column($json['data'], 'usuario'));
    }

    public function testSemParametrosDevolve25RegistrosDosMaisRecentesParaOsMaisAntigos(): void
    {
        $ids = [];

        for ($dia = 1; $dia <= 30; $dia++) {
            $ids[$dia] = $this->registrarEvento(['created_at' => sprintf('2026-12-%02d 08:00:00', $dia)]);
        }

        $operador = $this->superadmin();
        $primeira = $this->json($this->consultar($operador));
        $segunda  = $this->json($this->consultar($operador, 'start=25'));
        $meio     = $this->json($this->consultar($operador, 'start=10&length=10'));
        $todos    = $this->json($this->consultar($operador, 'length=100'));
        $alem     = $this->json($this->consultar($operador, 'start=500'));

        $this->assertCount(25, $primeira['data']);
        $this->assertSame($ids[30], $primeira['data'][0]['id']);
        $this->assertSame($ids[6], $primeira['data'][24]['id']);
        $this->assertSame([30, 30], [$primeira['recordsTotal'], $primeira['recordsFiltered']]);
        $this->assertSame([$ids[5], $ids[4], $ids[3], $ids[2], $ids[1]], array_column($segunda['data'], 'id'));
        $this->assertSame(
            array_map(static fn (int $dia): int => $ids[$dia], range(20, 11)),
            array_column($meio['data'], 'id'),
        );
        $this->assertCount(30, $todos['data']);
        $this->assertSame([[], 30, 30], [$alem['data'], $alem['recordsTotal'], $alem['recordsFiltered']]);
    }

    public function testParametrosVaziosUsamOsPadroes(): void
    {
        $this->registrarEvento();

        $json = $this->json($this->consultar($this->superadmin(), implode('&', [
            'draw=', 'start=', 'length=', 'modulo=', 'entidade_tipo=', 'acao=', 'resultado=', 'usuario=',
            'data_inicial=', 'data_final=', 'descricao=', 'search[value]=',
        ])));

        $this->assertSame([0, 1, 1], [$json['draw'], $json['recordsTotal'], $json['recordsFiltered']]);
        $this->assertCount(1, $json['data']);
    }

    /**
     * @param string $consulta Parâmetros que a validação precisa recusar, sem devolver nenhum dado.
     */
    #[DataProvider('parametrosInvalidos')]
    public function testRecusaParametrosInvalidosComErro422(string $consulta): void
    {
        $this->registrarEvento(['descricao' => 'DESCRICAO-RESERVADA']);

        $resposta = $this->consultar($this->superadmin(), $consulta);

        $resposta->assertStatus(422);
        $this->assertSame([
            'sucesso'  => false,
            'tipo'     => 'validacao',
            'codigo'   => 'LISTAGEM_AUDITORIA_INVALIDA',
            'mensagem' => 'Parâmetros de consulta inválidos.',
        ], $this->json($resposta));
        $resposta->assertDontSee('DESCRICAO-RESERVADA');
        $this->assertStringContainsString('no-store', $resposta->response()->getHeaderLine('Cache-Control'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function parametrosInvalidos(): array
    {
        $ordem = 'order[0][column]=0&order[0][dir]=asc';

        return [
            'draw texto'                    => ['draw=abc'],
            'draw negativo'                 => ['draw=-1'],
            'draw acima do limite'          => ['draw=1000000000'],
            'draw como lista'               => ['draw[]=1'],
            'start negativo'                => ['start=-1'],
            'start texto'                   => ['start=um'],
            'length zero'                   => ['length=0'],
            'length -1 (todos, do DataTables)' => ['length=-1'],
            'length acima de 100'           => ['length=101'],
            'length texto'                  => ['length=dez'],
            'length decimal'                => ['length=2.5'],
            'resultado desconhecido'        => ['resultado=pendente'],
            'resultado em caixa alta'       => ['resultado=CONCLUIDA'],
            'data inicial inexistente'      => ['data_inicial=2026-02-30'],
            'data inicial brasileira'       => ['data_inicial=16/12/2026'],
            'data final texto'              => ['data_final=hoje'],
            'modulo como lista'             => ['modulo[]=contas'],
            'modulo como mapa'              => ['modulo[a]=contas'],
            'descricao como lista'          => ['descricao[]=x'],
            'modulo longo demais'           => ['modulo=' . str_repeat('a', 51)],
            'tipo de entidade longo demais' => ['entidade_tipo=' . str_repeat('a', 51)],
            'acao longa demais'             => ['acao=' . str_repeat('a', 51)],
            'usuario longo demais'          => ['usuario=' . str_repeat('a', 121)],
            'descricao longa demais'        => ['descricao=' . str_repeat('a', 256)],
            'order sem columns'             => [$ordem],
            'order sem direcao'             => ['order[0][column]=0&columns[0][data]=data'],
            'order com coluna em texto'     => ['order[0][column]=abc&order[0][dir]=asc&columns[0][data]=data'],
            'order com coluna inexistente'  => ['order[0][column]=9&order[0][dir]=asc&columns[0][data]=data'],
            'order com coluna negativa'     => ['order[0][column]=-1&order[0][dir]=asc&columns[0][data]=data'],
            'order com campo desconhecido'  => [$ordem . '&columns[0][data]=id'],
            'order pela descricao'          => [$ordem . '&columns[0][data]=descricao'],
            'order pela coluna fisica'      => [$ordem . '&columns[0][data]=created_at'],
            'order com injecao de SQL'      => [$ordem . '&columns[0][data]=data%3BDROP%20TABLE%20users'],
            'order com direcao invalida'    => ['order[0][column]=0&order[0][dir]=sideways&columns[0][data]=data'],
            'order com injecao na direcao'  => ['order[0][column]=0&order[0][dir]=asc%3BDROP&columns[0][data]=data'],
            'order em texto'                => ['order=asc'],
            'regra de order em texto'       => ['order[0]=asc'],
            'columns em texto'              => [$ordem . '&columns=data'],
            'campo da coluna como lista'    => [$ordem . '&columns[0][data][]=data'],
        ];
    }

    public function testPeriodoInvertidoDevolve422ComMensagemEspecifica(): void
    {
        $resposta = $this->consultar($this->superadmin(), 'data_inicial=2026-12-11&data_final=2026-12-10');

        $resposta->assertStatus(422);
        $json = $this->json($resposta);
        $this->assertSame('LISTAGEM_AUDITORIA_INVALIDA', $json['codigo']);
        $this->assertSame('A data inicial não pode ser posterior à data final.', $json['mensagem']);
    }

    public function testFiltrosCombinadosValemJuntosEOTotalIgnoraOsFiltros(): void
    {
        $maria = $this->criarUsuarioComNome('maria.souza', 'Maria Souza');
        $alvo  = $this->registrarEvento([
            'usuario_id'    => $maria,
            'modulo'        => 'contas',
            'entidade_tipo' => 'conta',
            'acao'          => 'desativar_conta',
            'resultado'     => 'concluida',
            'descricao'     => 'Conta desativada.',
            'created_at'    => '2026-12-10 09:00:00',
        ]);
        $this->registrarEvento(['created_at' => '2026-12-10 09:00:00']);
        $this->registrarEvento(['usuario_id' => $maria, 'created_at' => '2026-12-20 09:00:00']);

        $consulta = http_build_query([
            'modulo'        => 'contas',
            'entidade_tipo' => 'conta',
            'acao'          => 'desativar_conta',
            'resultado'     => 'concluida',
            'usuario'       => 'maria',
            'data_inicial'  => '2026-12-10',
            'data_final'    => '2026-12-11',
            'descricao'     => 'desativada',
        ]);

        $json = $this->json($this->consultar($this->superadmin(), $consulta));

        $this->assertSame([$alvo], array_column($json['data'], 'id'));
        $this->assertSame([3, 1], [$json['recordsTotal'], $json['recordsFiltered']]);
    }

    public function testBuscaNaDescricaoAceitaAcentosETrataCuringasComoTexto(): void
    {
        $comAcento = $this->registrarEvento(['descricao' => 'Desativação recusada: 100% dos integrantes.']);
        $this->registrarEvento(['descricao' => 'Desativação recusada: 1000 integrantes.']);
        $operador = $this->superadmin();

        $acentos  = $this->json($this->consultar($operador, 'descricao=' . rawurlencode('desativação')));
        $porcento = $this->json($this->consultar($operador, 'descricao=' . rawurlencode('100%')));

        $this->assertSame(2, $acentos['recordsFiltered']);
        $this->assertSame([$comAcento], array_column($porcento['data'], 'id'));
    }

    /**
     * @param list<int> $esperadoCrescente Posições dos quatro eventos (ver o trait) em ordem crescente.
     */
    #[DataProvider('ordenacoes')]
    public function testOrdenaPeloCampoDaColunaIndicadaNoFormatoDoDataTables(
        string $campo,
        array $esperadoCrescente,
    ): void {
        $ids      = $this->registrarQuatroEventosComPosicoesDistintas();
        $operador = $this->superadmin();
        // `resultado` tem empate: o desempate é sempre do mais recente ao mais antigo.
        $esperadoDecrescente = $campo === 'resultado' ? [1, 3, 4, 2] : array_reverse($esperadoCrescente);

        $crescente   = $this->json($this->consultar($operador, $this->ordenacao($campo, 'asc')));
        $decrescente = $this->json($this->consultar($operador, $this->ordenacao($campo, 'desc')));

        $this->assertSame(
            array_map(static fn (int $posicao): int => $ids[$posicao], $esperadoCrescente),
            array_column($crescente['data'], 'id'),
        );
        $this->assertSame(
            array_map(static fn (int $posicao): int => $ids[$posicao], $esperadoDecrescente),
            array_column($decrescente['data'], 'id'),
        );
    }

    /**
     * @return array<string, array{string, list<int>}>
     */
    public static function ordenacoes(): array
    {
        return [
            'data'          => ['data', [1, 2, 3, 4]],
            'usuario'       => ['usuario', [2, 4, 1, 3]],
            'modulo'        => ['modulo', [3, 2, 4, 1]],
            'entidade_tipo' => ['entidade_tipo', [3, 1, 4, 2]],
            'acao'          => ['acao', [1, 3, 4, 2]],
            'resultado'     => ['resultado', [4, 2, 3, 1]],
        ];
    }

    public function testNaoPermiteOrdenarPelaColunaDeDescricao(): void
    {
        $this->registrarEvento();

        $this->consultar($this->superadmin(), $this->ordenacao('descricao', 'asc'))->assertStatus(422);
    }

    public function testSoAPrimeiraRegraDeOrdenacaoConta(): void
    {
        $ids = $this->registrarQuatroEventosComPosicoesDistintas();

        $json = $this->json($this->consultar(
            $this->superadmin(),
            $this->ordenacao('modulo', 'asc') . '&order[1][column]=99&order[1][dir]=qualquer',
        ));

        $this->assertSame([$ids[3], $ids[2], $ids[4], $ids[1]], array_column($json['data'], 'id'));
    }

    public function testBuscaGlobalDoDataTablesNaoFiltraAConsulta(): void
    {
        $this->registrarEvento();
        $this->registrarEvento();

        $json = $this->json($this->consultar($this->superadmin(), 'search[value]=nada&search[regex]=false'));

        $this->assertSame([2, 2], [$json['recordsTotal'], $json['recordsFiltered']]);
    }

    public function testDescricaoComHtmlChegaComoTextoEmJson(): void
    {
        $descricao = '<script>alert("x")</script> & <b>negrito</b>';
        $this->registrarEvento(['descricao' => $descricao]);

        $resposta = $this->consultar($this->superadmin());

        $this->assertSame($descricao, $this->json($resposta)['data'][0]['descricao']);
        $this->assertStringContainsString('application/json', $resposta->response()->getHeaderLine('Content-Type'));
    }

    public function testFiltrosTrazARelacaoEntreModulosEntidadesEAcoesOsResultadosEOsUsuarios(): void
    {
        $maria = $this->criarUsuarioComNome('maria.souza', 'Maria Souza');
        $ana   = $this->criarUsuarioComNome('ana.lima', 'Ana Lima');
        $this->registrarCombinacao('contas', 'conta', 'desativar_conta', $ana);
        $this->registrarCombinacao('contas', 'conta', 'alterar_nome_conta', $ana);
        $this->registrarCombinacao('contas', 'convite', 'emitir_convite', null);
        $this->registrarCombinacao('perfil', 'perfil', 'alterar_nome', $maria);
        $this->registrarCombinacao('perfil', 'perfil', 'alterar_nome', $ana);

        $resposta = $this->actingAs($this->superadmin())->get('admin/auditoria/filtros');

        $resposta->assertOK();
        $this->assertSame([
            'sucesso'    => true,
            'modulos'    => [
                [
                    'modulo'    => 'contas',
                    'entidades' => [
                        ['entidade_tipo' => 'conta', 'acoes' => ['alterar_nome_conta', 'desativar_conta']],
                        ['entidade_tipo' => 'convite', 'acoes' => ['emitir_convite']],
                    ],
                ],
                [
                    'modulo'    => 'perfil',
                    'entidades' => [
                        ['entidade_tipo' => 'perfil', 'acoes' => ['alterar_nome']],
                    ],
                ],
            ],
            'resultados' => [
                ['resultado' => 'concluida', 'rotulo' => 'Concluída'],
                ['resultado' => 'recusada', 'rotulo' => 'Recusada'],
                ['resultado' => 'erro', 'rotulo' => 'Erro'],
            ],
            'usuarios'   => ['Ana Lima', 'Maria Souza'],
        ], $this->json($resposta));
        $this->assertStringContainsString('no-store', $resposta->response()->getHeaderLine('Cache-Control'));
    }

    public function testFiltrosSemEventosDevolveListasVaziasEOsResultadosFixos(): void
    {
        $json = $this->json($this->actingAs($this->superadmin())->get('admin/auditoria/filtros'));

        $this->assertSame([], $json['modulos']);
        $this->assertSame([], $json['usuarios']);
        $this->assertSame(['concluida', 'recusada', 'erro'], array_column($json['resultados'], 'resultado'));
    }

    public function testSemAcessosAdministrarEmRotaSemFiltroOEscopoVazioNaoRevelaNada(): void
    {
        $this->registrarEvento(['descricao' => 'DESCRICAO-RESERVADA']);
        $comum    = $this->criarConta('conta.comum', 'user');
        $operador = $this->superadmin();

        // Rotas sem o filtro de permissão: só o escopo do próprio controller protege os dados.
        $this->withRoutes([
            ['GET', 'sem-filtro/consultar', '\App\Controllers\AuditoriaController::consultar'],
            ['GET', 'sem-filtro/filtros', '\App\Controllers\AuditoriaController::filtros'],
        ]);

        $consulta = $this->json($this->actingAs($comum)->get('sem-filtro/consultar'));
        $filtros  = $this->json($this->actingAs($comum)->get('sem-filtro/filtros'));
        $controle = $this->json($this->actingAs($operador)->get('sem-filtro/consultar'));

        $this->assertSame([0, 0, []], [$consulta['recordsTotal'], $consulta['recordsFiltered'], $consulta['data']]);
        $this->assertSame([[], []], [$filtros['modulos'], $filtros['usuarios']]);
        // Controle: quem tem a permissão enxerga o evento pela mesma rota.
        $this->assertSame(1, $controle['recordsTotal']);
    }

    public function testFalhaInesperadaNaConsultaDevolve500SemDetalhesTecnicos(): void
    {
        $modelo = $this->createMock(EventoAuditoriaModel::class);
        $modelo->method('consultar')->willThrowException(new RuntimeException('SELECT segredo FROM users'));
        Factories::injectMock('models', EventoAuditoriaModel::class, $modelo);

        $resposta = $this->consultar($this->superadmin());

        $resposta->assertStatus(500);
        $this->assertSame([
            'sucesso'  => false,
            'tipo'     => 'inesperado',
            'codigo'   => 'LISTAGEM_AUDITORIA_INDISPONIVEL',
            'mensagem' => 'Não foi possível carregar os registros de auditoria. Tente novamente.',
        ], $this->json($resposta));
        $resposta->assertDontSee('segredo');
        $this->assertTrue(TestLogger::didLog('error', 'Falha ao consultar a auditoria', false));
        $this->assertFalse(TestLogger::didLog('error', 'segredo', false));
    }

    public function testFalhaInesperadaNosFiltrosDevolve500SemDetalhesTecnicos(): void
    {
        $modelo = $this->createMock(EventoAuditoriaModel::class);
        $modelo->method('opcoesDeFiltros')->willThrowException(new RuntimeException('SELECT segredo FROM users'));
        Factories::injectMock('models', EventoAuditoriaModel::class, $modelo);

        $resposta = $this->actingAs($this->superadmin())->get('admin/auditoria/filtros');

        $resposta->assertStatus(500);
        $this->assertSame([
            'sucesso'  => false,
            'tipo'     => 'inesperado',
            'codigo'   => 'FILTROS_AUDITORIA_INDISPONIVEL',
            'mensagem' => 'Não foi possível carregar os filtros da auditoria. Tente novamente.',
        ], $this->json($resposta));
        $resposta->assertDontSee('segredo');
        $this->assertTrue(TestLogger::didLog('error', 'Falha ao carregar os filtros da auditoria', false));
        $this->assertFalse(TestLogger::didLog('error', 'segredo', false));
    }

    private function superadmin(): User
    {
        return $this->criarConta('super.auditoria', 'superadmin');
    }

    private function consultar(User $operador, string $consulta = ''): TestResponse
    {
        $endereco = 'admin/auditoria/consultar' . ($consulta === '' ? '' : '?' . $consulta);

        return $this->actingAs($operador)->get($endereco);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(TestResponse $resposta): array
    {
        $dados = json_decode($resposta->getJSON(), true);

        $this->assertIsArray($dados);

        return $dados;
    }

    /**
     * Parâmetros de ordenação como o DataTables os envia para as sete colunas da tabela da interface,
     * com a descrição fora da ordenação.
     */
    private function ordenacao(string $campo, string $direcao): string
    {
        $colunas = ['data', 'usuario', 'modulo', 'entidade_tipo', 'acao', 'descricao', 'resultado'];
        $partes  = [];

        foreach ($colunas as $indice => $nome) {
            $partes[] = "columns[{$indice}][data]={$nome}";
            $partes[] = "columns[{$indice}][orderable]=" . ($nome === 'descricao' ? 'false' : 'true');
        }

        $partes[] = 'order[0][column]=' . array_search($campo, $colunas, true);
        $partes[] = 'order[0][dir]=' . $direcao;

        return implode('&', $partes);
    }
}
