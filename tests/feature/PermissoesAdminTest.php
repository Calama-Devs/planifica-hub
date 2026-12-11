<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Migrations\AdicionaChaveNumericaAosGrupos;
use App\Database\Migrations\AdicionaNomeNormalizadoAosGrupos;
use App\Database\Migrations\RemoveTabelasLegadasDeGrupos;
use App\Models\GrupoModel;
use App\Models\GrupoPermissaoModel;
use App\Models\GrupoUsuarioModel;
use App\Models\PermissaoModel;
use App\Services\PermissaoService;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Models\UserModel;
use CodeIgniter\Shield\Test\AuthenticationTesting;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\DOMParser;
use CodeIgniter\Test\FeatureTestTrait;
use Config\AuthGroups;
use Config\Database;
use Config\Services;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

final class PermissoesAdminTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use AuthenticationTesting;

    protected $namespace = null;

    private UserModel $userModel;

    protected function setUp(): void
    {
        $this->resetServices();
        parent::setUp();
        $_SESSION = [];

        $this->userModel = model(UserModel::class);

        $this->seed(\App\Database\Seeds\PermissoesSeeder::class);
    }

    protected function tearDown(): void
    {
        foreach (['grupos_permissoes', 'grupos'] as $tabela) {
            if ($this->db->tableExists($tabela)) {
                $this->db->table($tabela)->emptyTable();
            }
        }

        $_SESSION = [];

        if ($this->db->tableExists('eventos_auditoria')) {
            $this->db->table('eventos_auditoria')
                ->where('modulo', 'permissoes')
                ->whereIn('acao', ['criar_grupo', 'listar_grupos', 'consultar_grupo', 'reativar_grupo', 'editar_grupo'])
                ->delete();
        }

        parent::tearDown();
    }

    public function testAcessoNegadoParaUsuarioDeslogado(): void
    {
        $this->get('admin/permissoes')->assertRedirectTo(route_to('login'));

        $this->get('admin/permissoes/listar')->assertRedirectTo(route_to('login'));
        $this->get('admin/permissoes/grupos/admin')->assertRedirectTo(route_to('login'));
    }

    public function testAcessoNegadoParaUsuarioSemPermissaoGruposConsultar(): void
    {
        $usuarioComum = $this->criarUsuario('user');
        $usuarioComum->addPermission('acessos.administrar');

        $resposta = $this->actingAs($usuarioComum)->withSession()->get('admin/permissoes');
        $resposta->assertRedirectTo(rtrim(site_url('/'), '/'));
        $resposta->assertSessionHas('error');
    }

    public function testListagemNegadaParaUsuarioSemPermissaoGruposConsultar(): void
    {
        $usuarioComum = $this->criarUsuario('user');
        $usuarioComum->addPermission('acessos.administrar');

        $resposta = $this->actingAs($usuarioComum)->get('admin/permissoes/listar');
        $resposta->assertStatus(403);
        $this->actingAs($usuarioComum)
            ->get('admin/permissoes/grupos/admin')
            ->assertStatus(403);

        $this->seeNumRecords(2, 'eventos_auditoria', [
            'modulo'     => 'permissoes',
            'usuario_id' => $usuarioComum->id,
            'resultado'  => 'recusada',
        ]);
    }

    public function testSuperadminAcessaPaginaGruposEPermissoesComControlesPreparados(): void
    {
        $superadmin = $this->criarUsuario('superadmin');

        $resposta = $this->actingAs($superadmin)->withSession()->get('admin/permissoes');

        $resposta->assertOK();
        $resposta->assertSee('Grupos e permissões');
        $resposta->assertSee('Criar grupo');
        $resposta->assertSee('Grupo');
        $resposta->assertSee('Descrição');
        $resposta->assertSee('Usuários vinculados');
        $resposta->assertSee('Ações');

        $html = (string) $resposta->getBody();
        $this->assertStringContainsString('id="tabela-grupos"', $html);
        $this->assertStringContainsString('id="alerta-erro-grupos"', $html);
        $this->assertStringContainsString('data-url="' . url_to('permissoes.grupos.listar') . '"', $html);
        $this->assertStringContainsString('data-pode-editar-grupo="true"', $html);
        $this->assertStringContainsString('data-pode-desativar-grupo="true"', $html);
        $this->assertStringContainsString('data-pode-administrar-acessos="true"', $html);
        $this->assertStringContainsString('href="' . site_url('admin/permissoes/grupos/novo') . '"', $html);
        $this->assertStringContainsString('data-destino="' . site_url('admin/permissoes/grupos/novo') . '"', $html);
        $this->assertStringNotContainsString('btn-icon-text disabled', $html);
    }

    public function testVisitanteNaoAcessaPaginaNemEnvioDeCriarGrupo(): void
    {
        $this->get('admin/permissoes/grupos/novo')->assertRedirectTo(route_to('login'));
        $this->post('admin/permissoes/grupos/novo', [
            'nome'       => 'Coordenador',
            csrf_token() => csrf_hash(),
        ])->assertRedirectTo(route_to('login'));
    }

    public function testAcessosAdministrarNaoAutorizaAbrirNemEnviarFormularioDeGrupo(): void
    {
        $operador = $this->criarUsuario('user');
        $operador->addPermission('acessos.administrar');
        $gruposAntes = setting('AuthGroups.groups');

        $envio = $this->actingAs($operador)->withSession()->post('admin/permissoes/grupos/novo', [
            'nome'       => 'Coordenador',
            csrf_token() => csrf_hash(),
        ]);
        $envio->assertRedirectTo(rtrim(site_url('/'), '/'));
        $envio->assertSessionHas('error');
        $this->assertSame($gruposAntes, setting('AuthGroups.groups'));
        $this->dontSeeInDatabase('eventos_auditoria', [
            'usuario_id' => $operador->id,
            'acao'       => 'criar_grupo',
            'resultado'  => 'concluida',
        ]);

        $formulario = $this->withSession()->get('admin/permissoes/grupos/novo');
        $formulario->assertRedirectTo(rtrim(site_url('/'), '/'));
        $formulario->assertSessionHas('error');
    }

    public function testDelegacaoSemPermissaoDeCriarNaoAutorizaCadastroEAuditaRecusa(): void
    {
        $operador = $this->criarUsuario('admin');
        $operador->addPermission('grupos.permissoes_contas');
        $gruposAntes = setting('AuthGroups.groups');

        $this->actingAs($operador)->withSession()->get('admin/permissoes/grupos/novo')
            ->assertRedirectTo(rtrim(site_url('/'), '/'));

        $this->withSession()->post('admin/permissoes/grupos/novo', [
            'nome'       => 'Coordenador',
            'permissoes' => ['contas.desativar'],
            csrf_token() => csrf_hash(),
        ])->assertRedirectTo(rtrim(site_url('/'), '/'));

        $this->assertSame($gruposAntes, setting('AuthGroups.groups'));
        $this->dontSeeInDatabase('eventos_auditoria', [
            'usuario_id' => $operador->id,
            'acao'       => 'criar_grupo',
            'resultado'  => 'concluida',
        ]);
        $this->seeInDatabase('eventos_auditoria', [
            'usuario_id' => $operador->id,
            'acao'       => 'criar_grupo',
            'resultado'  => 'recusada',
        ]);
    }

    public function testSuperadminAbrePaginaCriarGrupoComFormularioECatalogoPorCategoria(): void
    {
        $superadmin = $this->criarUsuario('superadmin');

        $resposta = $this->actingAs($superadmin)->withSession()->get('admin/permissoes/grupos/novo');
        $resposta->assertOK();
        $resposta->assertSee('Criar grupo');
        $resposta->assertSee('Informações do grupo');
        $resposta->assertSee('Nome do grupo');
        $resposta->assertSee('Descrição');
        $resposta->assertSee('Permissões');
        $resposta->assertSee('Marcar todas');
        $resposta->assertSee('Desmarcar todas');
        $resposta->assertSee('Salvar grupo');
        $resposta->assertSee('Cancelar');
        $resposta->assertSee('contas.consultar');
        $resposta->assertSee('acessos.administrar');

        $html = (string) $resposta->getBody();
        $this->assertStringContainsString('id="form-grupo"', $html);
        $this->assertStringContainsString('id="accordion-permissoes"', $html);
        $this->assertStringContainsString('id="modal-sair-sem-salvar"', $html);
        $this->assertStringContainsString('contador-categoria', $html);
    }

    public function testOperadorSemAdministrarAcessosPodeAtribuirPermissaoQuePossuiAoCriarGrupo(): void
    {
        $operador = $this->criarUsuario('user');
        $operador->addPermission('grupos.criar', 'contas.consultar');

        $resposta = $this->actingAs($operador)->withSession()->get('admin/permissoes/grupos/novo');
        $resposta->assertOK();

        $formulario = (new DOMParser())->withString((string) $resposta->getBody());
        $this->assertTrue($formulario->seeXPath('//input[@value="contas.consultar" and not(@disabled)]'));
        $this->assertTrue($formulario->seeXPath('//input[@value="contas.criar" and @disabled]'));

        $envio = $this->withSession()->post('admin/permissoes/grupos/novo', [
            'nome'       => 'Coordenador',
            'permissoes' => ['contas.consultar'],
            csrf_token() => csrf_hash(),
        ]);
        $envio->assertRedirectTo(route_to('dashboard'));
        $envio->assertSessionHas('success');

        $grupo     = model(GrupoModel::class)->where('nome', 'Coordenador')->first();
        $permissao = model(PermissaoModel::class)->buscarPorIdentificador('contas.consultar');
        $this->assertNotNull($grupo);
        $this->assertNotNull($permissao);
        $this->seeInDatabase('grupos_permissoes', [
            'grupo_id'     => $grupo['id'],
            'permissao_id' => $permissao['id'],
        ]);
    }

    /** @param list<string> $delegaveis */
    #[DataProvider('categoriasDelegaveis')]
    public function testDelegacaoHabilitaESalvaSomentePermissoesDaCategoria(
        string $delegacao,
        array $delegaveis,
        string $permissaoForaDaCategoria,
    ): void {
        $operador = $this->criarUsuario('user');
        $operador->addPermission('grupos.criar', $delegacao);

        $resposta = $this->actingAs($operador)->withSession()->get('admin/permissoes/grupos/novo');
        $resposta->assertOK();
        $formulario = (new DOMParser())->withString((string) $resposta->getBody());
        foreach ($delegaveis as $identificador) {
            $this->assertSame($identificador === 'grupos.criar', $operador->can($identificador));
            $this->assertTrue($formulario->seeXPath('//input[@value="' . $identificador . '" and not(@disabled)]'));
        }
        $this->assertTrue($formulario->seeXPath('//input[@value="' . $delegacao . '" and @disabled]'));
        $this->assertTrue($formulario->seeXPath('//input[@value="' . $permissaoForaDaCategoria . '" and @disabled]'));

        $this->withSession()->post('admin/permissoes/grupos/novo', [
            'nome'       => 'Grupo delegado',
            'permissoes' => $delegaveis,
            csrf_token() => csrf_hash(),
        ])->assertSessionHas('success');

        $grupo = model(GrupoModel::class)->where('nome', 'Grupo delegado')->first();
        $this->assertNotNull($grupo);
        $this->assertEqualsCanonicalizing(
            $delegaveis,
            setting('AuthGroups.matrix')[$grupo['identificador']],
        );
        $this->dontSeeInDatabase('auth_groups_users', ['group' => $grupo['identificador']]);
        $this->seeInDatabase('eventos_auditoria', [
            'usuario_id'  => $operador->id,
            'acao'        => 'criar_grupo',
            'entidade_id' => $grupo['identificador'],
            'resultado'   => 'concluida',
        ]);
    }

    /** @return array<string, array{string, list<string>, string}> */
    public static function categoriasDelegaveis(): array
    {
        return [
            'contas' => [
                'grupos.permissoes_contas',
                ['contas.consultar', 'contas.criar', 'contas.editar', 'contas.desativar', 'contas.reativar'],
                'acessos.administrar',
            ],
            'acessos' => [
                'grupos.permissoes_acessos',
                ['acessos.administrar'],
                'grupos.consultar',
            ],
            'grupos' => [
                'grupos.permissoes_grupos',
                ['grupos.consultar', 'grupos.criar', 'grupos.editar', 'grupos.desativar', 'grupos.reativar'],
                'contas.consultar',
            ],
        ];
    }

    public function testDelegacaoRecusaPermissoesForaDaListaEAPermissaoDeDelegar(): void
    {
        $operador = $this->criarUsuario('user');
        $operador->addPermission('grupos.criar', 'grupos.permissoes_contas');
        model(PermissaoModel::class)->insert([
            'identificador' => 'contas.exportar',
            'descricao'     => 'Exportar contas',
            'origem'        => 'customizada',
        ]);

        $resposta = $this->actingAs($operador)->withSession()->get('admin/permissoes/grupos/novo');
        $resposta->assertOK();
        $formulario = (new DOMParser())->withString((string) $resposta->getBody());
        $recusadas = [
            'contas.exportar',
            'acessos.administrar',
            'grupos.consultar',
            'grupos.permissoes_contas',
            'grupos.permissoes_acessos',
            'grupos.permissoes_grupos',
        ];
        foreach ($recusadas as $identificador) {
            $this->assertTrue($formulario->seeXPath('//input[@value="' . $identificador . '" and @disabled]'));
            $this->withSession()->post('admin/permissoes/grupos/novo', [
                'nome'       => 'Operações de contas',
                'permissoes' => ['contas.consultar', $identificador],
                csrf_token() => csrf_hash(),
            ])->assertSessionHas('errors');
        }

        $this->dontSeeInDatabase('grupos', ['nome' => 'Operações de contas']);
        $this->assertSame(0, $this->db->table('grupos_permissoes')->countAllResults());
        $this->seeNumRecords(count($recusadas), 'eventos_auditoria', [
            'usuario_id' => $operador->id,
            'acao'       => 'criar_grupo',
            'resultado'  => 'recusada',
        ]);
    }

    public function testVisitanteNaoAcessaPaginaEditarGrupo(): void
    {
        $this->get('admin/permissoes/grupos/admin/editar')->assertRedirectTo(route_to('login'));
    }

    public function testPaginaEditarGrupoExigePermissaoGruposEditar(): void
    {
        $operador = $this->criarUsuario('user');
        $operador->addPermission('grupos.consultar');

        $resposta = $this->actingAs($operador)->withSession()->get('admin/permissoes/grupos/admin/editar');
        $resposta->assertRedirectTo(rtrim(site_url('/'), '/'));
        $resposta->assertSessionHas('error');
    }

    public function testSuperadminAbrePaginaEditarGrupoComFormularioDeEdicao(): void
    {
        $superadmin = $this->criarUsuario('superadmin');

        $resposta = $this->actingAs($superadmin)->withSession()->get('admin/permissoes/grupos/admin/editar');
        $resposta->assertOK();
        $resposta->assertSee('Editar grupo');
        $resposta->assertSee('Salvar alterações');
        $resposta->assertSee('Cancelar');
        $resposta->assertSee('afeta todos os usuários que fazem parte dele');
        $resposta->assertSee('Carregando dados do grupo...');
        $resposta->assertDontSee('Salvar grupo');
        $resposta->assertDontSee('modulos.rif');

        $html = (string) $resposta->getBody();
        $this->assertStringContainsString('data-modo="edicao"', $html);
        $this->assertStringContainsString(
            'data-url-consulta="' . url_to('permissoes.grupos.consultar', 'admin') . '"',
            $html
        );
        $this->assertStringContainsString('action="' . url_to('permissoes.grupos.atualizar', 'admin') . '"', $html);
        $this->assertStringContainsString('id="modal-sair-sem-salvar"', $html);
        $this->assertStringContainsString('id="estado-erro-consulta-grupo"', $html);
    }

    public function testPaginaEditarGrupoRecusaIdentificadorInvalido(): void
    {
        $superadmin = $this->criarUsuario('superadmin');

        $this->expectException(PageNotFoundException::class);

        $this->actingAs($superadmin)->withSession()->get('admin/permissoes/grupos/grupo~invalido/editar');
    }

    public function testSalvarGrupoRecusaDadosInvalidosEPreservaPreenchimento(): void
    {
        $superadmin = $this->criarUsuario('superadmin');

        $resposta = $this->actingAs($superadmin)->withSession()->post('admin/permissoes/grupos/novo', [
            'nome'       => 'ab',
            'descricao'  => 'Descrição preservada',
            'permissoes' => ['permissao.inexistente'],
            csrf_token() => csrf_hash(),
        ]);

        $resposta->assertRedirect();
        $resposta->assertSessionHas('error');
        $resposta->assertSessionHas('errors');
        $this->dontSeeInDatabase('grupos', ['nome' => 'ab']);
        $this->seeInDatabase('eventos_auditoria', [
            'usuario_id' => $superadmin->id,
            'acao'       => 'criar_grupo',
            'resultado'  => 'recusada',
        ]);
    }

    public function testSalvarGrupoValidoGravaVinculosEIntegraComShield(): void
    {
        $superadmin = $this->criarUsuario('superadmin');

        $resposta = $this->actingAs($superadmin)->withSession()->post('admin/permissoes/grupos/novo', [
            'nome'       => '  Coordenador  ',
            'descricao'  => "Coordenação de curso\r\nOrganização de atividades",
            'permissoes' => ['contas.consultar', 'contas.consultar'],
            csrf_token() => csrf_hash(),
        ]);

        $resposta->assertRedirectTo(route_to('permissoes.index'));
        $resposta->assertSessionHas('success', 'O grupo "Coordenador" foi criado com sucesso.');
        $grupo = model(GrupoModel::class)->where('nome', 'Coordenador')->first();
        $this->assertNotNull($grupo);
        $identificador = $grupo['identificador'];
        $this->assertMatchesRegularExpression('/\Agrupo_[a-f0-9]{12}\z/', $identificador);
        $this->assertSame("Coordenação de curso\nOrganização de atividades", $grupo['descricao']);
        $permissao = model(PermissaoModel::class)->buscarPorIdentificador('contas.consultar');
        $this->assertNotNull($permissao);
        $this->assertGreaterThan(0, (int) $grupo['id']);

        $this->seeInDatabase('grupos_permissoes', [
            'grupo_id'     => $grupo['id'],
            'permissao_id' => $permissao['id'],
        ]);
        $this->dontSeeInDatabase('auth_groups_users', ['group' => $identificador]);
        $this->seeInDatabase('eventos_auditoria', [
            'usuario_id'    => $superadmin->id,
            'modulo'        => 'permissoes',
            'acao'          => 'criar_grupo',
            'entidade_tipo' => 'grupo',
            'entidade_id'   => $identificador,
            'descricao'     => 'Grupo criado com as permissões: contas.consultar.',
            'resultado'     => 'concluida',
        ]);

        $novoUsuario = $this->criarUsuario('user');
        $novoUsuario->addGroup($identificador);
        $this->assertTrue($novoUsuario->can('contas.consultar'));
        $this->assertFalse($novoUsuario->can('acessos.administrar'));
        $listagem = service('permissaoService')->listarGrupos(pesquisa: 'Coordenador');
        $this->assertSame([$identificador], array_column($listagem['grupos'], 'identificador'));
        $this->withSession()->get("admin/permissoes/grupos/$identificador")->assertJSONFragment([
            'data' => ['identificador' => $identificador, 'nome' => 'Coordenador', 'ativo' => true],
        ]);
    }

    public function testSalvarGrupoComApenasPermissaoDeCriarRedirecionaParaInicio(): void
    {
        $operador = $this->criarUsuario('user');
        $operador->addPermission('grupos.criar');

        $resposta = $this->actingAs($operador)->withSession()->post('admin/permissoes/grupos/novo', [
            'nome'       => 'Coordenador',
            csrf_token() => csrf_hash(),
        ]);

        $resposta->assertRedirectTo(route_to('dashboard'));
        $resposta->assertSessionHas('success', 'O grupo "Coordenador" foi criado com sucesso.');
        $this->seeInDatabase('grupos', ['nome' => 'Coordenador']);
    }

    public function testRecusaPermissaoQueOperadorNaoPossui(): void
    {
        $operador = $this->criarUsuario('user');
        $operador->addPermission('grupos.criar');
        $this->actingAs($operador)->withSession()->post('admin/permissoes/grupos/novo', [
            'nome'       => 'Coordenador',
            'permissoes' => ['contas.criar'],
            csrf_token() => csrf_hash(),
        ])->assertSessionHas('errors');

        $this->dontSeeInDatabase('grupos', ['nome' => 'Coordenador']);
        $this->seeInDatabase('eventos_auditoria', [
            'usuario_id' => $operador->id,
            'acao'       => 'criar_grupo',
            'resultado'  => 'recusada',
        ]);
    }

    public function testServicoDistingueFaltaDeAcessoAoCadastroDePermissaoNaoAtribuivel(): void
    {
        $dados = ['nome' => 'Coordenador', 'permissoes' => ['contas.criar']];
        $operador = $this->criarUsuario('user');
        $this->actingAs($operador);
        $servico = service('permissaoService');

        $cadastroNegado = $servico->salvarGrupo($dados);
        $this->assertSame('permissao', $cadastroNegado['tipo']);
        $this->assertSame('GRUPO_SEM_PERMISSAO', $cadastroNegado['codigo']);
        $this->assertSame([], $cadastroNegado['erros']);

        auth()->logout();
        $operadorRestrito = $this->criarUsuario('user');
        $operadorRestrito->addPermission('grupos.criar');
        $this->actingAs($operadorRestrito);
        $atribuicaoNegada = $servico->salvarGrupo($dados);
        $this->assertSame('permissao', $atribuicaoNegada['tipo']);
        $this->assertSame('GRUPO_PERMISSAO_NAO_ATRIBUIVEL', $atribuicaoNegada['codigo']);
        $this->assertArrayHasKey('permissoes', $atribuicaoNegada['erros']);
    }

    public function testRejeitaPermissaoInexistenteOuInativa(): void
    {
        $operador = $this->criarUsuario('user');
        $operador->addPermission('grupos.criar', 'grupos.permissoes_contas');
        $permissoes = model(PermissaoModel::class);
        $permissao = $permissoes->buscarPorIdentificador('contas.consultar');
        $this->assertNotNull($permissao);
        $permissoes->delete($permissao['id']);

        $this->actingAs($operador);
        $servico = service('permissaoService');
        foreach (['contas.consultar', 'modulos.rif'] as $identificador) {
            $resultado = $servico->salvarGrupo(['nome' => 'Coordenador', 'permissoes' => [$identificador]]);
            $this->assertSame('validacao', $resultado['tipo']);
            $this->assertArrayHasKey('permissoes', $resultado['erros']);
        }
        $this->dontSeeInDatabase('grupos', ['nome' => 'Coordenador']);
    }

    public function testNomeSuperadminNaoHerdaPermissoesNativasENomeDuplicadoERecusado(): void
    {
        $this->actingAs($this->criarUsuario('superadmin'));
        $servico = service('permissaoService');
        $resultado = $servico->salvarGrupo(['nome' => 'Superadmin']);
        $this->assertTrue($resultado['sucesso']);
        $identificador = $resultado['grupo']['identificador'];
        $this->assertNotSame('superadmin', $identificador);
        $this->assertSame([], setting('AuthGroups.matrix')[$identificador]);
        $this->assertContains('acessos.administrar', setting('AuthGroups.matrix')['superadmin']);

        $repetido = $servico->salvarGrupo(['nome' => 'superadmin ']);
        $this->assertFalse($repetido['sucesso']);
        $this->assertArrayHasKey('nome', $repetido['erros']);
    }

    public function testMigracoesPreservamPermissoesEMembrosDoGrupoExistente(): void
    {
        $this->comEsquemaLegado($this->verificarPreservacaoDoGrupoExistente(...));
    }

    private function verificarPreservacaoDoGrupoExistente(): void
    {
        $identificadorLegado = 'grupo_' . str_repeat('a', 64);
        $usuario = $this->criarUsuario('user');
        $permissao = model(PermissaoModel::class)->buscarPorIdentificador('contas.consultar');
        $this->assertNotNull($permissao);

        $chaveNumerica = new AdicionaChaveNumericaAosGrupos(Database::forge($this->db));
        $nomeNormalizado = new AdicionaNomeNormalizadoAosGrupos(Database::forge($this->db));
        $chaveNumerica->down();
        $nomeNormalizado->down();
        try {
            $this->db->table('grupos')->insert([
                'identificador' => $identificadorLegado,
                'nome'          => 'Coordenação',
            ]);
            $this->db->table('grupos_permissoes')->insert([
                'id'           => 42,
                'grupo_id'     => $identificadorLegado,
                'permissao_id' => $permissao['id'],
                'created_at'   => '2026-11-29 12:34:56',
            ]);
            $this->db->table('auth_groups_users')->insert([
                'user_id'    => $usuario->id,
                'group'      => $identificadorLegado,
                'created_at' => '2026-11-29 12:34:56',
            ]);
            $this->assertSame(['contas.consultar'], (new AuthGroups())->matrix[$identificadorLegado]);
        } finally {
            $nomeNormalizado->up();
            $chaveNumerica->up();
        }

        $grupo = model(GrupoModel::class)->where('identificador', $identificadorLegado)->first();
        $this->assertNotNull($grupo);
        $this->assertSame('coordenação', $grupo['nome_normalizado']);
        $this->seeInDatabase('grupos_permissoes', [
            'id'           => 42,
            'grupo_id'     => $grupo['id'],
            'permissao_id' => $permissao['id'],
        ]);

        config(AuthGroups::class)->carregarGruposCadastrados();
        $integrante = $this->userModel->findById($usuario->id);
        $this->assertInstanceOf(User::class, $integrante);
        $this->assertTrue($integrante->inGroup($identificadorLegado));
        $this->assertTrue($integrante->can('contas.consultar'));
        $this->assertFalse($integrante->can('acessos.administrar'));

        $chaveNumerica->down();
        try {
            $nomeNormalizado->down();
            $this->assertNotContains('nome_normalizado', array_column($this->db->getFieldData('grupos'), 'name'));
            $this->seeInDatabase('grupos_permissoes', [
                'id'           => 42,
                'grupo_id'     => $identificadorLegado,
                'permissao_id' => $permissao['id'],
            ]);
            $tabela = $this->db->escapeIdentifiers($this->db->prefixTable('grupos_permissoes'));
            $this->assertSame([], $this->db->query("PRAGMA foreign_key_check($tabela)")->getResultArray());
            $this->assertSame(1, (int) $this->db->query('PRAGMA foreign_keys')->getRowArray()['foreign_keys']);
        } finally {
            $nomeNormalizado->up();
            $chaveNumerica->up();
        }

        $this->actingAs($this->criarUsuario('superadmin'));
        $servico = service('permissaoService');
        $duplicado = $servico->salvarGrupo(['nome' => ' COORDENAÇÃO ']);
        $this->assertArrayHasKey('nome', $duplicado['erros']);
        $this->assertTrue($servico->salvarGrupo(['nome' => 'Coordenacao'])['sucesso']);
    }

    public function testCadastroLegadoAguardaAConversaoDaChaveDosGrupos(): void
    {
        $this->comEsquemaLegado($this->verificarCadastroDuranteConversaoDaChave(...));
    }

    private function verificarCadastroDuranteConversaoDaChave(): void
    {
        $operador = $this->criarUsuario('superadmin');
        $this->actingAs($operador);
        $servico = service('permissaoService');
        $migracao = new AdicionaChaveNumericaAosGrupos(Database::forge($this->db));
        $dados = ['nome' => 'Coordenador', 'permissoes' => ['contas.consultar']];

        $migracao->down();
        try {
            $resultado = $servico->salvarGrupo($dados);
            $this->assertFalse($resultado['sucesso']);
            $this->assertSame('GRUPO_MIGRACOES_PENDENTES', $resultado['codigo']);
            $this->dontSeeInDatabase('grupos', ['nome' => 'Coordenador']);
            $this->assertSame(0, $this->db->table('grupos_permissoes')->countAllResults());
            $this->seeInDatabase('eventos_auditoria', [
                'usuario_id' => $operador->id,
                'acao'       => 'criar_grupo',
                'resultado'  => 'erro',
            ]);
        } finally {
            $migracao->up();
        }

        $this->assertTrue($servico->salvarGrupo($dados)['sucesso']);
    }

    private function comEsquemaLegado(callable $verificar): void
    {
        $remocao = new RemoveTabelasLegadasDeGrupos(Database::forge($this->db));
        $remocao->down();
        try {
            $verificar();
        } finally {
            $remocao->up();
        }
    }

    public function testFalhaDeVinculoReverteGrupoEAuditaErro(): void
    {
        $tabela = $this->db->escapeIdentifiers($this->db->prefixTable('grupos_permissoes'));
        $this->db->query(
            "CREATE TRIGGER falha_vinculo BEFORE INSERT ON $tabela BEGIN SELECT RAISE(ABORT, 'falha'); END"
        );
        $this->verificarReversaoCadastro();
    }

    public function testFalhaDeAuditoriaReverteGrupoEVinculos(): void
    {
        $tabela = $this->db->escapeIdentifiers($this->db->prefixTable('eventos_auditoria'));
        $this->db->query(
            "CREATE TRIGGER falha_auditoria_grupo BEFORE INSERT ON $tabela "
            . "WHEN NEW.acao = 'criar_grupo' AND NEW.resultado = 'concluida' "
            . "BEGIN SELECT RAISE(ABORT, 'falha'); END"
        );
        $this->verificarReversaoCadastro();
    }

    private function verificarReversaoCadastro(): void
    {
        $operador = $this->criarUsuario('superadmin');
        $this->actingAs($operador)->withSession()->post('admin/permissoes/grupos/novo', [
            'nome'       => 'Coordenador',
            'permissoes' => ['contas.consultar'],
            csrf_token() => csrf_hash(),
        ])->assertSessionHas('error');

        $this->dontSeeInDatabase('grupos', ['nome' => 'Coordenador']);
        $this->assertSame(0, $this->db->table('grupos_permissoes')->countAllResults());
        $this->dontSeeInDatabase('eventos_auditoria', ['acao' => 'criar_grupo', 'resultado' => 'concluida']);
        $this->seeInDatabase('eventos_auditoria', [
            'usuario_id' => $operador->id,
            'acao'       => 'criar_grupo',
            'resultado'  => 'erro',
        ]);
    }

    public function testListagemServerSideRetornaGruposComUsuariosVinculadosEDestinos(): void
    {
        $superadmin = $this->criarUsuario('superadmin');
        $this->criarUsuario('admin');
        $this->criarUsuario('admin');

        $resposta = $this->actingAs($superadmin)->get('admin/permissoes/listar?draw=2&start=0&length=10');
        $resposta->assertOK();

        $json = json_decode($resposta->getJSON(), true);
        $this->assertIsArray($json);
        $this->assertSame(2, $json['draw']);
        $this->assertSame(5, $json['recordsTotal']);
        $this->assertSame(5, $json['recordsFiltered']);
        $this->assertCount(5, $json['data']);

        $porSlug = array_column($json['data'], null, 'identificador');
        $this->assertArrayHasKey('superadmin', $porSlug);
        $this->assertArrayHasKey('admin', $porSlug);
        $this->assertSame(1, $porSlug['superadmin']['usuarios_vinculados']);
        $this->assertTrue($porSlug['superadmin']['protegido']);
        $this->assertSame(2, $porSlug['admin']['usuarios_vinculados']);
        $this->assertFalse($porSlug['admin']['protegido']);
        $this->assertSame('ativo', $porSlug['admin']['situacao']);
        $this->assertTrue($porSlug['admin']['ativo']);
        $this->assertSame(
            site_url('admin/permissoes/grupos/admin/editar'),
            $porSlug['admin']['destinos']['editar']
        );
        $this->assertSame(
            site_url('admin/permissoes/grupos/admin/integrantes'),
            $porSlug['admin']['destinos']['integrantes']
        );
        $this->seeNumRecords(1, 'eventos_auditoria', [
            'modulo'     => 'permissoes',
            'acao'       => 'listar_grupos',
            'usuario_id' => $superadmin->id,
            'resultado'  => 'concluida',
        ]);
    }

    public function testConsultaIndividualMantemContratoEDadosDeProtecao(): void
    {
        $superadmin = $this->criarUsuario('superadmin');

        $resposta = $this->actingAs($superadmin)->get('admin/permissoes/grupos/superadmin');
        $resposta->assertOK();

        $json = json_decode($resposta->getJSON(), true);
        $this->assertIsArray($json);
        $this->assertSame('CONSULTA_GRUPO_OK', $json['codigo']);
        $this->assertSame('superadmin', $json['data']['identificador']);
        $this->assertTrue($json['data']['protegido']);
        $this->assertSame('ativo', $json['data']['situacao']);

        $this->seeInDatabase('eventos_auditoria', [
            'modulo'        => 'permissoes',
            'acao'          => 'consultar_grupo',
            'entidade_tipo' => 'grupo',
            'entidade_id'   => 'superadmin',
            'usuario_id'    => $superadmin->id,
            'resultado'     => 'concluida',
        ]);
    }

    public function testPermissaoIndividualDoShieldAutorizaConsultaDeGrupo(): void
    {
        $usuario = $this->criarUsuario('user');
        $usuario->addPermission('grupos.consultar');

        $this->actingAs($usuario)
            ->get('admin/permissoes/grupos/admin')
            ->assertOK();
    }

    public function testGrupoInexistenteRetorna404EAuditaRecusa(): void
    {
        $superadmin = $this->criarUsuario('superadmin');

        $resposta = $this->actingAs($superadmin)->get('admin/permissoes/grupos/nao-existe');
        $resposta->assertStatus(404);
        $resposta->assertJSONExact([
            'sucesso'  => false,
            'tipo'     => 'regra_negocio',
            'codigo'   => 'GRUPO_NAO_ENCONTRADO',
            'mensagem' => 'Grupo não encontrado.',
        ]);

        $this->seeNumRecords(1, 'eventos_auditoria', ['acao' => 'consultar_grupo']);
        $this->seeInDatabase('eventos_auditoria', [
            'modulo'        => 'permissoes',
            'acao'          => 'consultar_grupo',
            'entidade_tipo' => 'grupo',
            'entidade_id'   => 'nao-existe',
            'usuario_id'    => $superadmin->id,
            'resultado'     => 'recusada',
        ]);
    }

    public function testIdentificadorInvalidoRetorna422EAuditaUmaRecusa(): void
    {
        $superadmin = $this->criarUsuario('superadmin');
        $resposta = $this->actingAs($superadmin)->get('admin/permissoes/grupos/' . str_repeat('a', 256));
        $resposta->assertStatus(422);
        $resposta->assertJSONExact([
            'sucesso'  => false,
            'tipo'     => 'validacao',
            'codigo'   => 'CONSULTA_GRUPO_INVALIDA',
            'mensagem' => 'Identificador de grupo inválido.',
        ]);

        $this->seeNumRecords(1, 'eventos_auditoria', ['acao' => 'consultar_grupo']);
        $this->seeInDatabase('eventos_auditoria', [
            'modulo'      => 'permissoes',
            'acao'        => 'consultar_grupo',
            'entidade_id' => null,
            'usuario_id'  => $superadmin->id,
            'resultado'   => 'recusada',
            'descricao'   => 'Consulta recusada: identificador de grupo inválido.',
        ]);
    }

    public function testArgumentoInvalidoInternoRetorna500EAuditaErro(): void
    {
        $superadmin = $this->criarUsuario('superadmin');
        $grupoUsuarioModel = $this->createMock(GrupoUsuarioModel::class);
        $grupoUsuarioModel->expects($this->once())
            ->method('contarUsuariosPorGrupo')
            ->willThrowException(new InvalidArgumentException('Falha interna simulada.'));
        Services::injectMock('permissaoService', new PermissaoService(grupoUsuarioModel: $grupoUsuarioModel));

        $resposta = $this->actingAs($superadmin)->get('admin/permissoes/grupos/admin');
        $resposta->assertStatus(500);
        $resposta->assertJSONExact([
            'sucesso'  => false,
            'tipo'     => 'inesperado',
            'codigo'   => 'CONSULTA_GRUPO_INDISPONIVEL',
            'mensagem' => 'Não foi possível consultar o grupo.',
        ]);

        $this->seeNumRecords(1, 'eventos_auditoria', ['acao' => 'consultar_grupo']);
        $this->seeInDatabase('eventos_auditoria', [
            'modulo'      => 'permissoes',
            'acao'        => 'consultar_grupo',
            'entidade_id' => 'admin',
            'usuario_id'  => $superadmin->id,
            'resultado'   => 'erro',
        ]);
    }

    public function testListagemServerSideFiltraPorNomeOuDescricaoEPagina(): void
    {
        $superadmin = $this->criarUsuario('superadmin');

        $porNome = $this->actingAs($superadmin)->get('admin/permissoes/listar?search[value]=Desenvolvedor');
        $porNome->assertOK();
        $jsonNome = json_decode($porNome->getJSON(), true);
        $this->assertSame(5, $jsonNome['recordsTotal']);
        $this->assertSame(1, $jsonNome['recordsFiltered']);
        $this->assertSame('developer', $jsonNome['data'][0]['identificador']);

        $porDescricao = $this->actingAs($superadmin)->get(
            'admin/permissoes/listar?search[value]=editar%20dados%20de%20contas'
        );
        $porDescricao->assertOK();
        $jsonDescricao = json_decode($porDescricao->getJSON(), true);
        $this->assertSame(1, $jsonDescricao['recordsFiltered']);
        $this->assertSame('admin', $jsonDescricao['data'][0]['identificador']);

        $paginado = $this->actingAs($superadmin)->get('admin/permissoes/listar?start=2&length=2');
        $paginado->assertOK();
        $jsonPaginado = json_decode($paginado->getJSON(), true);
        $this->assertSame(5, $jsonPaginado['recordsTotal']);
        $this->assertCount(2, $jsonPaginado['data']);
    }

    /**
     * @param array<string, mixed> $parametros
     */
    #[DataProvider('provedorParametrosInvalidos')]
    public function testListagemServerSideRecusaParametrosInvalidos(array $parametros): void
    {
        $superadmin = $this->criarUsuario('superadmin');

        $this->actingAs($superadmin)->get('admin/permissoes/listar?' . http_build_query($parametros))
            ->assertStatus(422);

        $this->seeNumRecords(1, 'eventos_auditoria', [
            'modulo'     => 'permissoes',
            'acao'       => 'listar_grupos',
            'usuario_id' => $superadmin->id,
            'resultado'  => 'recusada',
        ]);
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function provedorParametrosInvalidos(): array
    {
        return [
            'limite acima de 100'  => [['length' => '101']],
            'limite zero'          => [['length' => '0']],
            'inicio negativo'      => [['start' => '-1']],
            'pesquisa muito longa' => [['search' => ['value' => str_repeat('a', 101)]]],
            'search malformado'    => [['search' => ['value' => ['invalido']]]],
        ];
    }

    public function testRotaNovaPermissaoRetorna404ParaRequisicaoDireta(): void
    {
        $superadmin = $this->criarUsuario('superadmin');

        $this->expectException(PageNotFoundException::class);

        $this->actingAs($superadmin)->get('admin/permissoes/nova');
    }

    public function testRotaSalvarPermissaoRetorna404ParaRequisicaoDireta(): void
    {
        $superadmin = $this->criarUsuario('superadmin');

        $this->expectException(PageNotFoundException::class);

        $this->actingAs($superadmin)->post('admin/permissoes/salvar', [
            'identificador' => 'teste.salvar',
            'descricao'     => 'Tentativa direta de persistência manual',
            csrf_token()    => csrf_hash(),
        ]);
    }

    public function testRotaEditarPermissaoRetorna404ParaRequisicaoDireta(): void
    {
        $superadmin = $this->criarUsuario('superadmin');

        $this->expectException(PageNotFoundException::class);

        $this->actingAs($superadmin)->get('admin/permissoes/editar/1');
    }

    public function testRotaAtualizarPermissaoRetorna404ParaRequisicaoDireta(): void
    {
        $superadmin = $this->criarUsuario('superadmin');

        $this->expectException(PageNotFoundException::class);

        $this->actingAs($superadmin)->post('admin/permissoes/atualizar/1', [
            'descricao'  => 'Tentativa direta de atualização manual',
            csrf_token() => csrf_hash(),
        ]);
    }

    public function testReativacaoDeGrupoExigeAutenticacaoEPermissaoGruposReativar(): void
    {
        $this->post('admin/permissoes/grupos/beta/reativar', [
            csrf_token() => csrf_hash(),
        ])->assertRedirectTo(route_to('login'));

        $usuarioComum = $this->criarUsuario('user');
        $usuarioComum->addPermission('grupos.consultar');
        service('settings')->set('AuthGroups.gruposInativos', ['beta']);

        $tela = $this->actingAs($usuarioComum)->withSession()->get('admin/permissoes?situacao=inativos');
        $tela->assertOK();
        $html = (string) $tela->getBody();
        $this->assertStringNotContainsString('id="modal-reativar-grupo"', $html);
        $this->assertStringNotContainsString('data-url-reativar', $html);
        $this->assertStringNotContainsString('data-pode-editar-grupo', $html);
        $this->assertStringNotContainsString('data-pode-desativar-grupo', $html);
        $this->assertStringContainsString('data-pode-administrar-acessos="false"', $html);
        $tela->assertDontSee('Criar grupo');
        $this->withSession()->get('admin/permissoes/listar?situacao=inativos')->assertOK();

        $resposta = $this->withSession()->post('admin/permissoes/grupos/beta/reativar', [
            csrf_token() => csrf_hash(),
        ]);
        $resposta->assertRedirectTo(rtrim(site_url('/'), '/'));
        $resposta->assertSessionHas('error');
        $this->assertSame(['beta'], setting('AuthGroups.gruposInativos'));
        $this->dontSeeInDatabase('eventos_auditoria', ['acao' => 'reativar_grupo', 'entidade_id' => 'beta']);
    }

    public function testOperadorVisualizaEReativaGrupoComPermissoesEspecificasEAuditoria(): void
    {
        $operador = $this->criarUsuario('user');
        $operador->addPermission('grupos.consultar', 'grupos.reativar');
        service('settings')->set('AuthGroups.gruposInativos', ['beta']);

        $telaInativos = $this->actingAs($operador)->withSession()->get('admin/permissoes?situacao=inativos');
        $telaInativos->assertOK();
        $telaInativos->assertSee('Grupos ativos');
        $this->assertStringContainsString('data-situacao="inativos"', (string) $telaInativos->getBody());
        $this->assertStringContainsString('id="modal-reativar-grupo"', (string) $telaInativos->getBody());

        $listagemInativos = $this->withSession()->get('admin/permissoes/listar?situacao=inativos');
        $listagemInativos->assertOK();
        $jsonInativos = json_decode($listagemInativos->getJSON(), true);
        $this->assertCount(1, $jsonInativos['data']);
        $this->assertSame('beta', $jsonInativos['data'][0]['identificador']);

        $this->withSession()
            ->get('admin/permissoes/listar?situacao=invalida')
            ->assertStatus(422);

        $reativacao = $this->withSession()->post('admin/permissoes/grupos/beta/reativar', [
            csrf_token() => csrf_hash(),
        ]);
        $reativacao->assertOK();
        $this->assertStringContainsString(
            'no-store',
            $reativacao->response()->getHeaderLine('Cache-Control')
        );

        $jsonReativacao = json_decode($reativacao->getJSON(), true);
        $this->assertTrue($jsonReativacao['sucesso']);
        $this->assertSame('GRUPO_REATIVADO', $jsonReativacao['codigo']);
        $this->assertArrayHasKey('csrf', $jsonReativacao);
        $this->assertNotEmpty($jsonReativacao['csrf']['hash']);

        $this->seeInDatabase('eventos_auditoria', [
            'modulo'        => 'permissoes',
            'acao'          => 'reativar_grupo',
            'entidade_tipo' => 'grupo',
            'entidade_id'   => 'beta',
            'usuario_id'    => $operador->id,
            'resultado'     => 'concluida',
        ]);
    }

    public function testReativaGrupoCadastradoERestauraPermissoesDosIntegrantes(): void
    {
        $operador = $this->criarUsuario('superadmin');
        $integrante = $this->criarUsuario('user');
        $identificador = $this->criarGrupoCadastradoInativo();

        $this->db->table('auth_groups_users')->insert([
            'user_id'    => $integrante->id,
            'group'      => $identificador,
            'created_at' => '2026-11-30 12:00:00',
        ]);
        $this->assertFalse($this->userModel->findById($integrante->id)?->can('contas.consultar'));

        $inativos = $this->actingAs($operador)->withSession()->get('admin/permissoes/listar?situacao=inativos');
        $inativos->assertOK();
        $inativos->assertJSONFragment(['data' => [['identificador' => $identificador, 'ativo' => false]]]);

        $this->withSession()->post("admin/permissoes/grupos/$identificador/reativar", [
            csrf_token() => csrf_hash(),
        ])->assertOK();

        $this->seeInDatabase('grupos', ['identificador' => $identificador, 'ativo' => 1]);
        $this->assertTrue($this->userModel->findById($integrante->id)?->can('contas.consultar'));
        $this->seeInDatabase('eventos_auditoria', [
            'usuario_id'  => $operador->id,
            'acao'        => 'reativar_grupo',
            'entidade_id' => $identificador,
            'descricao'   => 'Situação do grupo alterada de inativo para ativo.',
            'resultado'   => 'concluida',
        ]);

        $ativos = $this->withSession()->get("admin/permissoes/listar?situacao=ativos&search=$identificador");
        $ativos->assertOK();
        $ativos->assertJSONFragment(['data' => [['identificador' => $identificador, 'ativo' => true]]]);

        $this->withSession()->post("admin/permissoes/grupos/$identificador/reativar", [
            csrf_token() => csrf_hash(),
        ])->assertStatus(422);
        $reativacoes = $this->db->table('eventos_auditoria')
            ->where('acao', 'reativar_grupo')
            ->where('entidade_id', $identificador)
            ->countAllResults();
        $this->assertSame(1, $reativacoes);
    }

    public function testNaoReativaGrupoCadastradoComPermissaoForaDoEscopo(): void
    {
        $operador = $this->criarUsuario('user');
        $operador->addPermission('grupos.reativar');
        $identificador = $this->criarGrupoCadastradoInativo();

        $resposta = $this->actingAs($operador)->withSession()->post("admin/permissoes/grupos/$identificador/reativar", [
            csrf_token() => csrf_hash(),
        ]);
        $resposta->assertStatus(403);
        $resposta->assertJSONFragment(['codigo' => 'GRUPO_REATIVACAO_NAO_AUTORIZADA']);

        $this->seeInDatabase('grupos', ['identificador' => $identificador, 'ativo' => 0]);
        $this->dontSeeInDatabase('eventos_auditoria', [
            'acao'        => 'reativar_grupo',
            'entidade_id' => $identificador,
            'resultado'   => 'concluida',
        ]);
    }

    #[DataProvider('provedorFalhasDeReativacao')]
    public function testFalhaNaReativacaoMantemGrupoCadastradoInativo(
        string $tabela,
        string $operacao,
        string $condicao,
    ): void {
        $tabela = $this->db->escapeIdentifiers($this->db->prefixTable($tabela));
        $this->db->query(
            "CREATE TRIGGER falha_reativar_grupo BEFORE $operacao ON $tabela $condicao "
            . "BEGIN SELECT RAISE(ABORT, 'falha'); END"
        );

        $operador = $this->criarUsuario('superadmin');
        $identificador = $this->criarGrupoCadastradoInativo();

        $this->actingAs($operador)->withSession()->post("admin/permissoes/grupos/$identificador/reativar", [
            csrf_token() => csrf_hash(),
        ])->assertStatus(500);

        $this->seeInDatabase('grupos', ['identificador' => $identificador, 'ativo' => 0]);
        $this->dontSeeInDatabase('eventos_auditoria', [
            'acao'        => 'reativar_grupo',
            'entidade_id' => $identificador,
            'resultado'   => 'concluida',
        ]);
    }

    /** @return array<string, array{string, string, string}> */
    public static function provedorFalhasDeReativacao(): array
    {
        return [
            'alteração do grupo'    => ['grupos', 'UPDATE', 'WHEN NEW.ativo = 1'],
            'registro da auditoria' => ['eventos_auditoria', 'INSERT', "WHEN NEW.acao = 'reativar_grupo'"],
        ];
    }

    private function criarGrupoCadastradoInativo(): string
    {
        $identificador = 'grupo_1234abcd5678';
        $grupoId = model(GrupoModel::class)->insert([
            'identificador'    => $identificador,
            'nome'             => 'Coordenação',
            'nome_normalizado' => 'coordenação',
            'ativo'            => false,
        ]);
        $this->assertNotFalse($grupoId);
        $permissao = model(PermissaoModel::class)->buscarPorIdentificador('contas.consultar');
        $this->assertNotNull($permissao);
        $this->assertNotFalse(model(GrupoPermissaoModel::class)->insert([
            'grupo_id'     => $grupoId,
            'permissao_id' => $permissao['id'],
        ]));

        return $identificador;
    }

    public function testAtualizacaoDeGrupoExigeAutenticacaoEPermissaoAcessosAdministrar(): void
    {
        $semLogin = $this->withSession()->post('admin/permissoes/grupos/beta', [
            'nome'       => 'Beta Editado',
            csrf_token() => csrf_hash(),
        ]);
        $semLogin->assertRedirectTo(route_to('login'));

        $usuarioComum = $this->criarUsuario('user');
        $semPermissao = $this->actingAs($usuarioComum)->withSession()->post('admin/permissoes/grupos/beta', [
            'nome'       => 'Beta Editado',
            csrf_token() => csrf_hash(),
        ]);
        $semPermissao->assertStatus(403);
    }

    public function testSuperadminAtualizaGrupoComSucessoAuditoriaECsrf(): void
    {
        $superadmin = $this->criarUsuario('superadmin');

        $resposta = $this->actingAs($superadmin)->withSession()->post('admin/permissoes/grupos/beta', [
            'nome'       => 'Beta Atualizado',
            'descricao'  => 'Descrição atualizada via HTTP',
            'permissoes' => ['contas.consultar', 'contas.editar'],
            csrf_token() => csrf_hash(),
        ]);

        $resposta->assertOK();
        $this->assertStringContainsString(
            'no-store',
            $resposta->response()->getHeaderLine('Cache-Control')
        );

        $json = json_decode($resposta->getJSON(), true);
        $this->assertTrue($json['sucesso']);
        $this->assertArrayHasKey('csrf', $json);
        $this->assertNotEmpty($json['csrf']['hash']);

        $this->seeInDatabase('eventos_auditoria', [
            'modulo'        => 'permissoes',
            'acao'          => 'editar_grupo',
            'entidade_tipo' => 'grupo',
            'entidade_id'   => 'beta',
            'resultado'     => 'concluida',
        ]);
    }

    public function testAtualizacaoDeGrupoRetorna404ParaInexistenteE422ParaDadosInvalidos(): void
    {
        $superadmin = $this->criarUsuario('superadmin');

        $naoEncontrado = $this->actingAs($superadmin)->withSession()->post('admin/permissoes/grupos/inexistente', [
            'nome'       => 'Qualquer Nome',
            csrf_token() => csrf_hash(),
        ]);
        $naoEncontrado->assertStatus(404);
        $jsonNaoEncontrado = json_decode($naoEncontrado->getJSON(), true);
        $this->assertFalse($jsonNaoEncontrado['sucesso']);
        $this->assertSame('nao_encontrado', $jsonNaoEncontrado['tipo']);

        $invalido = $this->withSession()->post('admin/permissoes/grupos/beta', [
            'nome'       => '',
            csrf_token() => csrf_hash(),
        ]);
        $invalido->assertStatus(422);
        $jsonInvalido = json_decode($invalido->getJSON(), true);
        $this->assertFalse($jsonInvalido['sucesso']);
        $this->assertArrayHasKey('nome', $jsonInvalido['erros']);
    }

    private function criarUsuario(string $grupo): User
    {
        $this->userModel->save(new User([
            'username' => 'usuario.' . $grupo . '.' . bin2hex(random_bytes(4)),
            'active'   => true,
        ]));

        /** @var User $usuario */
        $usuario = $this->userModel->findById($this->userModel->getInsertID());
        $usuario->addGroup($grupo);

        return $usuario;
    }
}
