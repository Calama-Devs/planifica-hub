<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AuditoriaService;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Test\AuthenticationTesting;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;
use Tests\Support\Traits\CriaContasTrait;

/**
 * Rotas da tela de Auditoria: autorização com os filtros reais, opções dos filtros e endpoint JSON.
 */
final class AuditoriaTelaTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use AuthenticationTesting;
    use CriaContasTrait;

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
        $this->db->table('eventos_auditoria')->emptyTable();
        parent::tearDown();
    }

    public function testVisitanteEhRedirecionadoParaOLogin(): void
    {
        $this->get('admin/auditoria')->assertRedirectTo(site_url('login'));
        $this->get('admin/auditoria/listar')->assertRedirectTo(site_url('login'));
    }

    public function testUsuarioSemPermissaoNaoAcessaATelaNemAConsulta(): void
    {
        $comum = $this->criarConta('comum.auditoria', 'user');
        $this->inserirEvento();

        $this->actingAs($comum)->get('admin/auditoria')->assertRedirect();

        $resposta = $this->actingAs($comum)->get('admin/auditoria/listar');
        $resposta->assertStatus(403);
        $resposta->assertJSONFragment(['sucesso' => false, 'tipo' => 'permissao']);
        $this->assertStringNotContainsString('Conta desativada.', (string) $resposta->getBody());
    }

    public function testTelaRespeitaARecusaDoServiceMesmoComARotaLiberada(): void
    {
        $auditor = $this->criarConta('auditor.recusado', 'user', [AuditoriaService::PERMISSAO_CONSULTA]);
        // Simula o Service recusando (ex.: filtro da rota alterado ou regra de escopo nova).
        Services::injectMock('auditoriaService', new class extends AuditoriaService {
            public function listarOpcoesFiltros(?User $operador): array
            {
                return [
                    'sucesso'  => false,
                    'tipo'     => 'permissao',
                    'codigo'   => 'AUDITORIA_SEM_PERMISSAO',
                    'mensagem' => 'Sem permissão para consultar a auditoria.',
                ];
            }
        });

        $resposta = $this->actingAs($auditor)->get('admin/auditoria');

        $resposta->assertRedirectTo(config('Auth')->permissionDeniedRedirect());
        $resposta->assertSessionHas('error', lang('Auth.notEnoughPrivilege'));
        $this->assertStringNotContainsString('auditoria-filtros', (string) $resposta->getBody());
    }

    public function testTelaExibeOpcoesDosFiltrosEAUrlDaConsulta(): void
    {
        $auditor = $this->criarConta('auditor.tela', 'user', [AuditoriaService::PERMISSAO_CONSULTA]);
        $this->inserirEvento(['modulo' => 'perfil', 'acao' => 'alterar_nome', 'usuario_id' => $auditor->id]);

        $resposta = $this->actingAs($auditor)->get('admin/auditoria');

        $resposta->assertOK();
        $resposta->assertSeeElement('#auditoria-modulo option[value=perfil]');
        $resposta->assertSeeElement('#auditoria-acao option[value=alterar_nome]');
        $resposta->assertSeeElement('#auditoria-resultado option[value=recusada]');
        $html = (string) $resposta->getBody();
        $this->assertMatchesRegularExpression('/id="auditoria-data-inicial"[^>]*readonly/', $html);
        $resposta->assertSee('assets/vendor/bootstrap-datepicker/bootstrap-datepicker.min.js');
        $resposta->assertSee('assets/vendor/select2/select2.min.js');
        $this->assertStringContainsString('<option value="auditor.tela">auditor.tela</option>', $html);
        $this->assertStringContainsString('data-url-consulta="' . url_to('auditoria.listar') . '"', $html);
    }

    public function testConsultaDevolveRegistrosEPaginacaoEmJson(): void
    {
        $auditor = $this->criarConta('auditor.json', 'user', [AuditoriaService::PERMISSAO_CONSULTA]);
        $this->inserirEvento(['usuario_id' => $auditor->id]);
        $this->inserirEvento(['modulo' => 'perfil']);

        $resposta = $this->actingAs($auditor)->get('admin/auditoria/listar?modulo=contas&por_pagina=10');

        $resposta->assertOK();
        $dados = json_decode($resposta->getJSON(), true);
        $this->assertTrue($dados['sucesso']);
        $this->assertCount(1, $dados['registros']);
        $this->assertSame('auditor.json', $dados['registros'][0]['usuario']);
        $this->assertSame(1, $dados['paginacao']['total_registros']);
        $this->assertSame(10, $dados['paginacao']['por_pagina']);
    }

    public function testConsultaRecusaParametrosInvalidos(): void
    {
        $auditor = $this->criarConta('auditor.invalido', 'user', [AuditoriaService::PERMISSAO_CONSULTA]);

        $consultas = [
            'admin/auditoria/listar?ordenar=senha',
            'admin/auditoria/listar?por_pagina=1000',
            'admin/auditoria/listar?data_inicial=10/12/2026',
            'admin/auditoria/listar?resultado=qualquer',
            'admin/auditoria/listar?modulo[]=contas',
            'admin/auditoria/listar?data_inicial=2026-12-10&data_final=2026-12-01',
        ];

        foreach ($consultas as $consulta) {
            $resposta = $this->actingAs($auditor)->get($consulta);
            $resposta->assertStatus(422);
            $resposta->assertJSONFragment(['sucesso' => false, 'tipo' => 'validacao']);
        }
    }

    /**
     * @param array<string, mixed> $sobrescritas
     */
    private function inserirEvento(array $sobrescritas = []): void
    {
        $this->db->table('eventos_auditoria')->insert(array_replace([
            'modulo'        => 'contas',
            'usuario_id'    => null,
            'acao'          => 'desativar_conta',
            'entidade_tipo' => 'conta',
            'entidade_id'   => '42',
            'descricao'     => 'Conta desativada.',
            'resultado'     => 'concluida',
            'created_at'    => '2026-12-01 10:00:00',
        ], $sobrescritas));
    }
}
