<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Models\EventoAuditoriaModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Traits\CriaContasTrait;
use Tests\Support\Traits\RegistraEventosTrait;

/**
 * Consulta da auditoria pela Model: ordenação, paginação, contagens, filtros, escopo por módulo e
 * dados dos filtros.
 */
final class EventoAuditoriaConsultaTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use CriaContasTrait;
    use RegistraEventosTrait;

    protected $namespace = [
        'CodeIgniter\Shield',
        'CodeIgniter\Settings',
        'App',
    ];

    private EventoAuditoriaModel $eventos;

    protected function setUp(): void
    {
        $this->resetServices();
        parent::setUp();

        $this->eventos = new EventoAuditoriaModel($this->db);
    }

    protected function tearDown(): void
    {
        // A migration da auditoria bloqueia o rollback enquanto houver eventos gravados.
        $this->db->table('eventos_auditoria')->emptyTable();

        parent::tearDown();
    }

    public function testListaOsMaisRecentesPrimeiroEDesempataPeloIdentificador(): void
    {
        $antigo  = $this->registrarEvento(['created_at' => '2026-12-01 08:00:00']);
        $meioA   = $this->registrarEvento(['created_at' => '2026-12-05 08:00:00']);
        $meioB   = $this->registrarEvento(['created_at' => '2026-12-05 08:00:00']);
        $recente = $this->registrarEvento(['created_at' => '2026-12-09 08:00:00']);

        $this->assertSame([$recente, $meioB, $meioA, $antigo], $this->identificadores($this->eventos->consultar()));
    }

    public function testPaginaOsRegistrosEInformaTotalEFiltrados(): void
    {
        $ids = [];

        for ($dia = 1; $dia <= 7; $dia++) {
            $ids[$dia] = $this->registrarEvento([
                'created_at' => sprintf('2026-12-%02d 10:00:00', $dia),
                'resultado'  => $dia <= 3 ? 'erro' : 'concluida',
            ]);
        }

        $primeira     = $this->eventos->consultar([], 'data', 'desc', 0, 3);
        $ultima       = $this->eventos->consultar([], 'data', 'desc', 6, 3);
        $alem         = $this->eventos->consultar([], 'data', 'desc', 7, 3);
        $somenteErros = $this->eventos->consultar(['resultado' => 'erro'], 'data', 'desc', 0, 25);

        $this->assertSame([$ids[7], $ids[6], $ids[5]], $this->identificadores($primeira));
        $this->assertSame([$ids[1]], $this->identificadores($ultima));
        $this->assertSame([], $alem['registros']);
        $this->assertSame([7, 7], [$primeira['total'], $primeira['filtrados']]);
        $this->assertSame([7, 7], [$alem['total'], $alem['filtrados']]);
        $this->assertSame([7, 3], [$somenteErros['total'], $somenteErros['filtrados']]);
        $this->assertSame([$ids[3], $ids[2], $ids[1]], $this->identificadores($somenteErros));
    }

    public function testPaginaPadraoSaiDoIndiceDeDataSemOrdenarATabelaInteira(): void
    {
        $this->registrarEvento();

        $this->eventos->consultar();

        // A página é a última consulta executada (as contagens vêm antes). O plano é o do SQLite dos testes;
        // no MySQL o mesmo índice foi conferido com EXPLAIN em volume real.
        $sql   = (string) $this->db->getLastQuery();
        $plano = $this->db->query('EXPLAIN QUERY PLAN ' . $sql)->getResultArray();

        $detalhes = implode(' | ', array_column($plano, 'detail'));

        $this->assertStringContainsString('idx_eventos_auditoria_created_at', $detalhes);
        $this->assertStringNotContainsString('TEMP B-TREE', $detalhes);
    }

    public function testNuncaDevolveMaisDe100RegistrosPorRequisicao(): void
    {
        $linhas = [];

        for ($i = 0; $i < 105; $i++) {
            $linhas[] = $this->linhaDeEvento(['created_at' => '2026-12-10 12:00:00']);
        }

        $this->db->table('eventos_auditoria')->insertBatch($linhas);

        $this->assertSame(100, EventoAuditoriaModel::LIMITE_MAXIMO);
        $this->assertCount(100, $this->eventos->consultar([], 'data', 'desc', 0, 500)['registros']);
        $this->assertCount(25, $this->eventos->consultar()['registros']);
        $this->assertCount(1, $this->eventos->consultar([], 'data', 'desc', 0, 0)['registros']);
        $this->assertSame(105, $this->eventos->consultar([], 'data', 'desc', 0, 500)['total']);
    }

    public function testFiltraPorModuloTipoDeEntidadeAcaoEResultadoComValorExato(): void
    {
        // Quatro dos cinco eventos acertam cada filtro; o que erra tem um valor parecido, nunca igual.
        $alvo = $this->registrarCombinacao('contas', 'conta', 'desativar_conta', null, 'recusada');
        $this->registrarCombinacao('contas_extras', 'conta', 'desativar_conta', null, 'recusada');
        $this->registrarCombinacao('contas', 'conta_extra', 'desativar_conta', null, 'recusada');
        $this->registrarCombinacao('contas', 'conta', 'desativar_conta_extra', null, 'recusada');
        $this->registrarCombinacao('contas', 'conta', 'desativar_conta', null, 'erro');

        $this->assertSame(4, $this->eventos->consultar(['modulo' => 'contas'])['filtrados']);
        $this->assertSame(4, $this->eventos->consultar(['entidade_tipo' => 'conta'])['filtrados']);
        $this->assertSame(4, $this->eventos->consultar(['acao' => 'desativar_conta'])['filtrados']);
        $this->assertSame(4, $this->eventos->consultar(['resultado' => 'recusada'])['filtrados']);
        $this->assertSame([$alvo], $this->identificadores($this->eventos->consultar([
            'modulo'        => 'contas',
            'entidade_tipo' => 'conta',
            'acao'          => 'desativar_conta',
            'resultado'     => 'recusada',
        ])));
    }

    public function testIgnoraFiltrosVazios(): void
    {
        $this->registrarEvento();
        $this->registrarEvento(['modulo' => 'perfil']);

        $resultado = $this->eventos->consultar(['modulo' => '', 'usuario' => '', 'descricao' => '']);

        $this->assertSame([2, 2], [$resultado['total'], $resultado['filtrados']]);
    }

    public function testFiltraPorParteDoNomeOuDoUsernameDoUsuario(): void
    {
        $maria        = $this->criarUsuarioComNome('maria.souza', 'Maria Souza');
        $joao         = $this->criarUsuarioComNome('joao.lima', 'Joao Lima');
        $semNome      = $this->criarUsuarioComNome('sem.nome', null);
        $nomeVazio    = $this->criarUsuarioComNome('username.vazio', '');
        $eventoMaria  = $this->registrarEvento(['usuario_id' => $maria]);
        $eventoJoao   = $this->registrarEvento(['usuario_id' => $joao]);
        $eventoSem    = $this->registrarEvento(['usuario_id' => $semNome]);
        $eventoVazio  = $this->registrarEvento(['usuario_id' => $nomeVazio]);
        $this->registrarEvento(['usuario_id' => null]);

        $this->assertSame([$eventoMaria], $this->idsPorUsuario('souza'));
        $this->assertSame([$eventoMaria], $this->idsPorUsuario('SOUZA'));
        $this->assertSame([$eventoMaria], $this->idsPorUsuario('maria.souza'));
        $this->assertSame([$eventoJoao], $this->idsPorUsuario('joao'));
        $this->assertSame([$eventoSem], $this->idsPorUsuario('sem.nome'));
        $this->assertSame([$eventoVazio], $this->idsPorUsuario('username.vazio'));
        $this->assertSame([], $this->idsPorUsuario('ninguem'));
        // Curingas do LIKE são texto comum: `_` não vira "qualquer caractere" e `%` não casa tudo.
        $this->assertSame([], $this->idsPorUsuario('sem_nome'));
        $this->assertSame([], $this->idsPorUsuario('%'));
    }

    public function testRegistroTrazONomeDoUsuarioComReservaNoUsernameENuloParaProcessoAutomatico(): void
    {
        $maria     = $this->criarUsuarioComNome('maria.souza', 'Maria Souza');
        $semNome   = $this->criarUsuarioComNome('sem.nome', null);
        $nomeVazio = $this->criarUsuarioComNome('username.vazio', '');
        $this->registrarEvento(['usuario_id' => $maria, 'created_at' => '2026-12-04 10:00:00']);
        $this->registrarEvento(['usuario_id' => $semNome, 'created_at' => '2026-12-03 10:00:00']);
        $this->registrarEvento(['usuario_id' => $nomeVazio, 'created_at' => '2026-12-02 10:00:00']);
        $this->registrarEvento(['usuario_id' => null, 'created_at' => '2026-12-01 10:00:00']);

        $nomes = array_column($this->eventos->consultar()['registros'], 'usuario_nome');

        $this->assertSame(['Maria Souza', 'sem.nome', 'username.vazio', null], $nomes);
    }

    public function testEventoDeUsuarioComSoftDeleteContinuaComONome(): void
    {
        $removido = $this->criarUsuarioComNome('ex.servidor', 'Ex Servidor');
        $this->registrarEvento(['usuario_id' => $removido]);
        $this->db->table('users')->where('id', $removido)->update(['deleted_at' => '2026-12-12 09:00:00']);

        $registros = $this->eventos->consultar()['registros'];

        $this->assertSame('Ex Servidor', $registros[0]['usuario_nome']);
        $this->assertCount(1, $this->eventos->consultar(['usuario' => 'Ex Servidor'])['registros']);
    }

    public function testPeriodoIncluiOsDoisDiasInformados(): void
    {
        $this->registrarEvento(['created_at' => '2026-12-09 23:59:59']);
        $this->registrarEvento(['created_at' => '2026-12-10 00:00:00']);
        $this->registrarEvento(['created_at' => '2026-12-10 12:00:00']);
        $this->registrarEvento(['created_at' => '2026-12-10 23:59:59']);
        $this->registrarEvento(['created_at' => '2026-12-11 00:00:00']);

        $this->assertSame(4, $this->eventos->consultar(['data_inicial' => '2026-12-10'])['filtrados']);
        $this->assertSame(4, $this->eventos->consultar(['data_final' => '2026-12-10'])['filtrados']);
        $this->assertSame(3, $this->eventos->consultar([
            'data_inicial' => '2026-12-10',
            'data_final'   => '2026-12-10',
        ])['filtrados']);
        $this->assertSame(5, $this->eventos->consultar([
            'data_inicial' => '2026-12-09',
            'data_final'   => '2026-12-11',
        ])['filtrados']);
        $this->assertSame(0, $this->eventos->consultar([
            'data_inicial' => '2026-12-11',
            'data_final'   => '2026-12-10',
        ])['filtrados']);
    }

    public function testPeriodoVirandoOMesEOAno(): void
    {
        $this->registrarEvento(['created_at' => '2026-12-31 23:30:00']);
        $this->registrarEvento(['created_at' => '2027-01-01 00:30:00']);

        $this->assertSame(1, $this->eventos->consultar(['data_final' => '2026-12-31'])['filtrados']);
        $this->assertSame(1, $this->eventos->consultar(['data_inicial' => '2027-01-01'])['filtrados']);
    }

    #[DataProvider('datasInvalidas')]
    public function testRecusaDataInvalidaNoFiltroDePeriodo(string $data): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->eventos->consultar(['data_final' => $data]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function datasInvalidas(): array
    {
        return [
            'dia inexistente' => ['2026-02-30'],
            'formato brasileiro' => ['16/12/2026'],
            'texto' => ['hoje'],
        ];
    }

    public function testBuscaTrechoDaDescricaoSemDistinguirCaixaETrataCuringasComoTexto(): void
    {
        $senha      = $this->registrarEvento(['descricao' => 'Senha alterada.']);
        $porcento   = $this->registrarEvento(['descricao' => 'Desconto de 100% aplicado.']);
        $this->registrarEvento(['descricao' => 'Desconto de 1000 aplicado.']);
        $sublinhado = $this->registrarEvento(['descricao' => 'Item_um criado.']);
        $this->registrarEvento(['descricao' => 'ItemXum criado.']);
        $exclamacao = $this->registrarEvento(['descricao' => 'Alerta! senha.']);
        $this->registrarEvento(['descricao' => 'Alerta senha.']);

        $this->assertSame([$senha], $this->identificadores($this->eventos->consultar(['descricao' => 'SENHA alt'])));
        $this->assertSame([$porcento], $this->identificadores($this->eventos->consultar(['descricao' => '100%'])));
        $this->assertSame([$sublinhado], $this->identificadores($this->eventos->consultar(['descricao' => 'Item_um'])));
        // O `!` é o caractere de escape do LIKE: também precisa valer como texto comum.
        $this->assertSame([$exclamacao], $this->identificadores($this->eventos->consultar(['descricao' => 'Alerta!'])));
        $this->assertSame(7, $this->eventos->consultar(['descricao' => 'a'])['filtrados']);
    }

    public function testTextoMalIntencionadoNaoAlteraAConsultaNemOBanco(): void
    {
        $this->registrarEvento();

        // Um campo por vez: se algum deles concatenasse o texto no SQL, o `OR 1=1` traria o evento.
        foreach (['modulo', 'entidade_tipo', 'acao', 'resultado', 'usuario', 'descricao'] as $campo) {
            foreach (["'; DROP TABLE eventos_auditoria; --", '" OR 1=1 --', "' OR '1'='1"] as $texto) {
                $resultado = $this->eventos->consultar([$campo => $texto]);

                $this->assertSame(0, $resultado['filtrados'], "Campo {$campo}: {$texto}");
                $this->assertSame(1, $resultado['total']);
            }
        }

        $this->seeNumRecords(1, 'eventos_auditoria', []);
    }

    public function testCombinaTodosOsFiltrosComELogico(): void
    {
        $maria = $this->criarUsuarioComNome('maria.souza', 'Maria Souza');
        $joao  = $this->criarUsuarioComNome('joao.lima', 'Joao Lima');
        $base  = [
            'modulo'        => 'contas',
            'entidade_tipo' => 'conta',
            'acao'          => 'desativar_conta',
            'resultado'     => 'concluida',
            'usuario_id'    => $maria,
            'descricao'     => 'Conta desativada pelo administrador.',
            'created_at'    => '2026-12-10 09:00:00',
        ];
        $alvo = $this->registrarEvento($base);

        // Cada um destes erra em exatamente um critério e acerta todos os outros.
        $diferencas = [
            ['modulo' => 'perfil'],
            ['entidade_tipo' => 'perfil'],
            ['acao' => 'reativar_conta'],
            ['resultado' => 'erro'],
            ['usuario_id' => $joao],
            ['descricao' => 'Outro texto.'],
            ['created_at' => '2026-12-12 09:00:00'],
        ];

        foreach ($diferencas as $diferenca) {
            $this->registrarEvento($diferenca + $base);
        }

        $resultado = $this->eventos->consultar([
            'modulo'        => 'contas',
            'entidade_tipo' => 'conta',
            'acao'          => 'desativar_conta',
            'resultado'     => 'concluida',
            'usuario'       => 'maria',
            'descricao'     => 'desativada',
            'data_inicial'  => '2026-12-10',
            'data_final'    => '2026-12-11',
        ]);

        $this->assertSame([$alvo], $this->identificadores($resultado));
        $this->assertSame(8, $resultado['total']);
        $this->assertSame(1, $resultado['filtrados']);
    }

    /**
     * Quatro eventos com a posição de cada um diferente em cada coluna: qualquer coluna trocada
     * na ordenação mudaria a sequência esperada.
     *
     * @param list<int> $esperadoCrescente Posições (1 a 4, na ordem de criação) em ordem crescente.
     */
    #[DataProvider('ordenacoes')]
    public function testOrdenaPorCadaColunaPermitidaNosDoisSentidos(string $campo, array $esperadoCrescente): void
    {
        $ids = $this->registrarQuatroEventosComPosicoesDistintas();

        // `resultado` tem empate (dois "concluida"): ali o desempate é sempre do mais recente ao mais antigo.
        $esperadoDecrescente = $campo === 'resultado' ? [1, 3, 4, 2] : array_reverse($esperadoCrescente);

        $this->assertSame(
            $this->identificadoresNasPosicoes($ids, $esperadoCrescente),
            $this->identificadores($this->eventos->consultar([], $campo, 'asc')),
        );
        $this->assertSame(
            $this->identificadoresNasPosicoes($ids, $esperadoDecrescente),
            $this->identificadores($this->eventos->consultar([], $campo, 'DESC')),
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

    #[DataProvider('ordenacoesInvalidas')]
    public function testRecusaOrdenacaoForaDaListaPermitida(string $campo, string $direcao): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->eventos->consultar([], $campo, $direcao);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function ordenacoesInvalidas(): array
    {
        return [
            'descricao não ordena'        => ['descricao', 'asc'],
            'coluna que não existe'       => ['id_do_usuario', 'asc'],
            'coluna física, não o campo'  => ['created_at', 'asc'],
            'tentativa de injeção'        => ['data; DROP TABLE eventos_auditoria', 'asc'],
            'direção desconhecida'        => ['data', 'sideways'],
            'injeção na direção'          => ['data', 'asc; DROP TABLE eventos_auditoria'],
        ];
    }

    public function testRestringeRegistrosEContagensAosModulosPermitidos(): void
    {
        $contas = $this->registrarEvento(['modulo' => 'contas', 'created_at' => '2026-12-03 10:00:00']);
        $perfil = $this->registrarEvento(['modulo' => 'perfil', 'created_at' => '2026-12-02 10:00:00']);
        $this->registrarEvento(['modulo' => 'rif', 'created_at' => '2026-12-01 10:00:00']);

        $dois   = $this->eventos->consultar([], 'data', 'desc', 0, 25, ['contas', 'perfil']);
        $um     = $this->eventos->consultar([], 'data', 'desc', 0, 25, ['perfil']);
        $nenhum = $this->eventos->consultar([], 'data', 'desc', 0, 25, []);
        $todos  = $this->eventos->consultar([], 'data', 'desc', 0, 25, null);
        // Pedir um módulo fora do escopo não o revela, e o total também fica só com o que está no escopo.
        $fora   = $this->eventos->consultar(['modulo' => 'rif'], 'data', 'desc', 0, 25, ['contas']);

        $this->assertSame([$contas, $perfil], $this->identificadores($dois));
        $this->assertSame([2, 2], [$dois['total'], $dois['filtrados']]);
        $this->assertSame([$perfil], $this->identificadores($um));
        $this->assertSame([1, 1], [$um['total'], $um['filtrados']]);
        $this->assertSame([[], 0, 0], [$nenhum['registros'], $nenhum['total'], $nenhum['filtrados']]);
        $this->assertSame([3, 3], [$todos['total'], $todos['filtrados']]);
        $this->assertSame([[], 1, 0], [$fora['registros'], $fora['total'], $fora['filtrados']]);
    }

    public function testEscopoVaiTambemParaOFiltroDeUsuario(): void
    {
        $maria = $this->criarUsuarioComNome('maria.souza', 'Maria Souza');
        $this->registrarEvento(['modulo' => 'contas', 'usuario_id' => $maria]);
        $this->registrarEvento(['modulo' => 'rif', 'usuario_id' => $maria]);

        $resultado = $this->eventos->consultar(['usuario' => 'maria'], 'data', 'desc', 0, 25, ['contas']);

        $this->assertSame([1, 1], [$resultado['total'], $resultado['filtrados']]);
    }

    public function testOpcoesDeFiltrosTrazARelacaoEntreModulosEntidadesEAcoes(): void
    {
        $maria = $this->criarUsuarioComNome('maria.souza', 'Maria Souza');
        $ana   = $this->criarUsuarioComNome('ana.lima', 'Ana Lima');
        $this->criarUsuarioComNome('nunca.agiu', 'Nunca Agiu');
        $this->registrarCombinacao('perfil', 'perfil', 'alterar_senha', $maria);
        $this->registrarCombinacao('perfil', 'perfil', 'alterar_nome', $maria);
        $this->registrarCombinacao('perfil', 'perfil', 'alterar_nome', $ana);
        $this->registrarCombinacao('contas', 'conta', 'desativar_conta', $ana);
        $this->registrarCombinacao('contas', 'conta', 'alterar_nome_conta', $ana);
        $this->registrarCombinacao('contas', 'convite', 'emitir_convite', null);

        $opcoes = $this->eventos->opcoesDeFiltros();

        $this->assertSame([
            ['modulo' => 'contas', 'entidade_tipo' => 'conta', 'acao' => 'alterar_nome_conta'],
            ['modulo' => 'contas', 'entidade_tipo' => 'conta', 'acao' => 'desativar_conta'],
            ['modulo' => 'contas', 'entidade_tipo' => 'convite', 'acao' => 'emitir_convite'],
            ['modulo' => 'perfil', 'entidade_tipo' => 'perfil', 'acao' => 'alterar_nome'],
            ['modulo' => 'perfil', 'entidade_tipo' => 'perfil', 'acao' => 'alterar_senha'],
        ], $opcoes['combinacoes']);
        // Só quem tem evento, sem repetir e sem o "usuário" nulo dos processos automáticos.
        $this->assertSame(['Ana Lima', 'Maria Souza'], $opcoes['usuarios']);
    }

    public function testOpcoesDeFiltrosSeguemOEscopoPorModulo(): void
    {
        $maria = $this->criarUsuarioComNome('maria.souza', 'Maria Souza');
        $ana   = $this->criarUsuarioComNome('ana.lima', 'Ana Lima');
        $this->registrarCombinacao('perfil', 'perfil', 'alterar_nome', $maria);
        $this->registrarCombinacao('contas', 'conta', 'desativar_conta', $ana);

        $soPerfil = $this->eventos->opcoesDeFiltros(['perfil']);
        $nenhum   = $this->eventos->opcoesDeFiltros([]);

        $this->assertSame(
            [['modulo' => 'perfil', 'entidade_tipo' => 'perfil', 'acao' => 'alterar_nome']],
            $soPerfil['combinacoes'],
        );
        $this->assertSame(['Maria Souza'], $soPerfil['usuarios']);
        $this->assertSame(['combinacoes' => [], 'usuarios' => []], $nenhum);
    }

    public function testOpcoesDeFiltrosVaziasSemEventos(): void
    {
        $this->assertSame(['combinacoes' => [], 'usuarios' => []], $this->eventos->opcoesDeFiltros());
    }

    public function testResultadosDaConsultaSaoOsMesmosDaRegraDeValidacaoDoRegistro(): void
    {
        $regra = $this->eventos->getValidationRules()['resultado'];

        $this->assertSame(1, preg_match('/in_list\[([^\]]+)\]/', (string) $regra, $partes));
        $this->assertEqualsCanonicalizing(explode(',', $partes[1]), array_keys(EventoAuditoriaModel::RESULTADOS));
    }

    /**
     * @return list<int>
     */
    private function idsPorUsuario(string $trecho): array
    {
        return $this->identificadores($this->eventos->consultar(['usuario' => $trecho]));
    }

    /**
     * @param array<int, int> $ids
     * @param list<int>       $posicoes
     *
     * @return list<int>
     */
    private function identificadoresNasPosicoes(array $ids, array $posicoes): array
    {
        return array_map(static fn (int $posicao): int => $ids[$posicao], $posicoes);
    }

    /**
     * @param array{registros: list<array<string, mixed>>} $resultado
     *
     * @return list<int>
     */
    private function identificadores(array $resultado): array
    {
        return array_map(static fn (array $evento): int => (int) $evento['id'], $resultado['registros']);
    }
}
