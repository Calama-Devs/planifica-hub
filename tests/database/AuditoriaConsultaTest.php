<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Models\EventoAuditoriaModel;
use App\Services\AuditoriaService;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\Traits\CriaContasTrait;

/**
 * Consulta dos eventos de auditoria usada pela tela de Auditoria: autorização, filtros,
 * ordenação, paginação e opções dos filtros.
 */
final class AuditoriaConsultaTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use CriaContasTrait;

    protected $namespace = [
        'CodeIgniter\Shield',
        'CodeIgniter\Settings',
        'App',
    ];

    private AuditoriaService $servico;
    private User $auditor;
    private User $outroUsuario;

    protected function setUp(): void
    {
        $this->resetServices();
        parent::setUp();

        $this->servico      = new AuditoriaService(new EventoAuditoriaModel($this->db));
        $this->auditor      = $this->criarConta('auditor.consulta', 'user', [AuditoriaService::PERMISSAO_CONSULTA]);
        $this->outroUsuario = $this->criarConta('operador.contas', 'user');

        $this->db->table('users')->where('id', $this->auditor->id)->update(['nome_completo' => 'Ana Auditora']);
        $this->db->table('users')->where('id', $this->outroUsuario->id)->update(['nome_completo' => 'Bruno Operador']);
    }

    protected function tearDown(): void
    {
        // A migration da auditoria bloqueia o rollback enquanto houver eventos gravados.
        $this->db->table('eventos_auditoria')->emptyTable();

        parent::tearDown();
    }

    public function testRecusaConsultaSemPermissao(): void
    {
        $this->inserirEvento();

        foreach ([null, $this->outroUsuario] as $operador) {
            $resultado = $this->servico->listarEventos($operador, []);

            $this->assertFalse($resultado['sucesso']);
            $this->assertSame('permissao', $resultado['tipo']);
            $this->assertArrayNotHasKey('registros', $resultado);
        }

        $this->assertSame('permissao', $this->servico->listarOpcoesFiltros($this->outroUsuario)['tipo']);
    }

    public function testListaDoMaisRecenteParaOMaisAntigoComResponsavelFormatado(): void
    {
        $this->inserirEvento([
            'created_at' => '2026-12-01 08:00:00',
            'usuario_id' => null,
            'acao'       => 'expirar_convite',
        ]);
        $this->inserirEvento(['created_at' => '2026-12-10 14:30:05', 'resultado' => 'recusada']);

        $resultado = $this->servico->listarEventos($this->auditor, []);

        $this->assertTrue($resultado['sucesso']);
        $this->assertCount(2, $resultado['registros']);
        $this->assertSame([
            'data'             => '10/12/2026',
            'hora'             => '14:30:05',
            'usuario'          => 'Bruno Operador',
            'modulo'           => 'Contas',
            'entidade_tipo'    => 'Conta',
            'acao'             => 'Desativar conta',
            'descricao'        => 'Conta desativada.',
            'resultado'        => 'recusada',
            'resultado_rotulo' => 'Recusada',
        ], $resultado['registros'][0]);
        $this->assertSame('Sistema', $resultado['registros'][1]['usuario']);
        $this->assertSame('Expirar convite', $resultado['registros'][1]['acao']);
    }

    public function testAplicaFiltrosCombinados(): void
    {
        $this->inserirEvento([
            'created_at' => '2026-12-05 10:00:00',
            'descricao'  => 'Nome alterado de Ana para Ana Maria.',
        ]);
        $this->inserirEvento(['created_at' => '2026-12-05 11:00:00', 'modulo' => 'perfil']);
        $this->inserirEvento(['created_at' => '2026-12-05 12:00:00', 'resultado' => 'erro']);
        $this->inserirEvento(['created_at' => '2026-12-05 13:00:00', 'usuario_id' => $this->auditor->id]);
        $this->inserirEvento(['created_at' => '2026-12-09 09:00:00']);

        $resultado = $this->servico->listarEventos($this->auditor, [
            'modulo'       => 'contas',
            'resultado'    => 'concluida',
            'usuario'      => 'bruno',
            'data_inicial' => '2026-12-05',
            'data_final'   => '2026-12-05',
        ]);

        $this->assertSame(1, $resultado['paginacao']['total_registros']);
        $this->assertSame('Nome alterado de Ana para Ana Maria.', $resultado['registros'][0]['descricao']);

        $porDescricao = $this->servico->listarEventos($this->auditor, ['descricao' => 'Ana Maria']);
        $this->assertSame(1, $porDescricao['paginacao']['total_registros']);
    }

    public function testFiltroPorDescricaoTrataCuringasComoTextoLiteral(): void
    {
        $this->inserirEvento(['descricao' => 'Conta desativada.']);
        $this->inserirEvento(['descricao' => 'Cota ajustada para 100%.']);

        $resultado = $this->servico->listarEventos($this->auditor, ['descricao' => '%']);

        $this->assertSame(1, $resultado['paginacao']['total_registros']);
        $this->assertSame('Cota ajustada para 100%.', $resultado['registros'][0]['descricao']);
    }

    public function testPaginaOsResultadosEAjustaPaginaForaDoLimite(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $this->inserirEvento(['created_at' => sprintf('2026-12-%02d 10:00:00', $i)]);
        }

        $segunda = $this->servico->listarEventos($this->auditor, [], 2, 10);

        $this->assertCount(2, $segunda['registros']);
        $this->assertSame([
            'pagina_atual'    => 2,
            'total_paginas'   => 2,
            'total_registros' => 12,
            'por_pagina'      => 10,
            'inicio'          => 11,
            'fim'             => 12,
        ], $segunda['paginacao']);
        $this->assertSame('02/12/2026', $segunda['registros'][0]['data']);

        $alemDoFim = $this->servico->listarEventos($this->auditor, [], 99, 10);
        $this->assertSame(2, $alemDoFim['paginacao']['pagina_atual']);

        $quantidadeInvalida = $this->servico->listarEventos($this->auditor, [], 1, 7);
        $this->assertSame(AuditoriaService::ITENS_POR_PAGINA_PADRAO, $quantidadeInvalida['paginacao']['por_pagina']);
    }

    public function testOrdenaPelaColunaEscolhida(): void
    {
        $this->inserirEvento(['modulo' => 'perfil']);
        $this->inserirEvento(['modulo' => 'acessos']);
        $this->inserirEvento(['modulo' => 'contas']);

        $crescente = $this->servico->listarEventos($this->auditor, [], 1, 25, 'modulo', 'asc');
        $this->assertSame(['Acessos', 'Contas', 'Perfil'], array_column($crescente['registros'], 'modulo'));

        $decrescente = $this->servico->listarEventos($this->auditor, [], 1, 25, 'modulo', 'desc');
        $this->assertSame(['Perfil', 'Contas', 'Acessos'], array_column($decrescente['registros'], 'modulo'));
    }

    public function testRecusaPeriodoComDataFinalAnteriorAInicial(): void
    {
        $resultado = $this->servico->listarEventos($this->auditor, [
            'data_inicial' => '2026-12-10',
            'data_final'   => '2026-12-01',
        ]);

        $this->assertFalse($resultado['sucesso']);
        $this->assertSame('validacao', $resultado['tipo']);
        $this->assertSame('AUDITORIA_PERIODO_INVALIDO', $resultado['codigo']);
    }

    public function testRetornaPaginacaoVaziaSemEventos(): void
    {
        $resultado = $this->servico->listarEventos($this->auditor, []);

        $this->assertSame([], $resultado['registros']);
        $this->assertSame(0, $resultado['paginacao']['inicio']);
        $this->assertSame(0, $resultado['paginacao']['fim']);
        $this->assertSame(1, $resultado['paginacao']['total_paginas']);
    }

    public function testMontaOpcoesDosFiltrosComValoresRegistrados(): void
    {
        $this->inserirEvento(['modulo' => 'perfil', 'acao' => 'alterar_nome', 'entidade_tipo' => 'usuario']);
        $this->inserirEvento(['usuario_id' => $this->auditor->id]);
        $this->inserirEvento(['usuario_id' => null]);

        $resultado = $this->servico->listarOpcoesFiltros($this->auditor);
        $opcoes    = $resultado['opcoes'];

        $this->assertTrue($resultado['sucesso']);
        $this->assertSame([
            ['valor' => 'contas', 'rotulo' => 'Contas'],
            ['valor' => 'perfil', 'rotulo' => 'Perfil'],
        ], $opcoes['modulos']);
        $this->assertSame(['conta', 'usuario'], array_column($opcoes['entidades'], 'valor'));
        $this->assertSame(['alterar_nome', 'desativar_conta'], array_column($opcoes['acoes'], 'valor'));
        $this->assertSame(['concluida', 'recusada', 'erro'], array_column($opcoes['resultados'], 'valor'));
        $this->assertSame(['Ana Auditora', 'Bruno Operador'], $opcoes['usuarios']);
    }

    public function testRotulaIdentificadoresTecnicos(): void
    {
        $this->assertSame('Alterar nome conta', $this->servico->rotularIdentificador('alterar_nome_conta'));
        $this->assertSame('-', $this->servico->rotularIdentificador(''));
    }

    /**
     * @param array<string, mixed> $sobrescritas
     */
    private function inserirEvento(array $sobrescritas = []): void
    {
        $this->db->table('eventos_auditoria')->insert(array_replace([
            'modulo'        => 'contas',
            'usuario_id'    => $this->outroUsuario->id,
            'acao'          => 'desativar_conta',
            'entidade_tipo' => 'conta',
            'entidade_id'   => '42',
            'descricao'     => 'Conta desativada.',
            'resultado'     => 'concluida',
            'created_at'    => '2026-12-01 10:00:00',
        ], $sobrescritas));
    }
}
