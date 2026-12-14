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
        $_SESSION = [];

        if ($this->db->tableExists('eventos_auditoria')) {
            $this->db->table('eventos_auditoria')
                ->where('modulo', 'permissoes')
                ->whereIn('acao', ['listar_grupos', 'consultar_grupo', 'reativar_grupo', 'editar_grupo'])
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
        $resposta->assertDontSee('Criar grupo');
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
        $this->assertStringNotContainsString('btn-icon-text disabled', $html);
    }

    public function testRotasAntigasDeCadastroNaoCriamNemAlteramGrupos(): void
    {
        $superadmin = $this->criarUsuario('superadmin');
        $this->actingAs($superadmin);
        $gruposAntes = setting('AuthGroups.groups');
        $matrizAntes = setting('AuthGroups.matrix');
        $vinculosAntes = $this->db->table('auth_groups_users')->countAllResults();

        $url = 'admin/permissoes/grupos/novo';
        $this->withSession()->get($url)->assertStatus(404);
        $this->withSession()->post($url, [
            'nome'       => 'Grupo Alterado',
            'descricao'  => 'Tentativa de alterar grupo pela URL descontinuada',
            'permissoes' => ['contas.editar'],
            csrf_token() => csrf_hash(),
        ])->assertStatus(404);

        $this->assertSame($gruposAntes, setting('AuthGroups.groups'));
        $this->assertSame($matrizAntes, setting('AuthGroups.matrix'));
        $this->assertSame($vinculosAntes, $this->db->table('auth_groups_users')->countAllResults());
        $this->dontSeeInDatabase('eventos_auditoria', [
            'usuario_id' => $superadmin->id,
            'acao'       => 'criar_grupo',
            'resultado'  => 'concluida',
        ]);
    }

    public function testGrupoExistenteComIdentificadorNovoContinuaConsultavelEEditavel(): void
    {
        $grupos = setting('AuthGroups.groups');
        $grupos['novo'] = ['title' => 'Coordenação', 'description' => 'Grupo existente.'];
        setting('AuthGroups.groups', $grupos);

        $matriz = setting('AuthGroups.matrix');
        $matriz['novo'] = ['contas.consultar'];
        setting('AuthGroups.matrix', $matriz);

        $superadmin = $this->criarUsuario('superadmin');
        $superadmin->addGroup('novo');
        $this->actingAs($superadmin);

        $url = 'admin/permissoes/grupos/novo';
        $consulta = $this->withSession()->get($url);
        $consulta->assertOK();
        $this->assertSame('novo', json_decode($consulta->getJSON(), true)['data']['identificador']);
        $this->withSession()->get($url . '/editar')->assertOK();

        $this->withSession()->post($url, [
            'nome'       => 'Grupo Atualizado',
            'descricao'  => 'Grupo existente editado.',
            'permissoes' => ['contas.consultar', 'contas.editar'],
            csrf_token() => csrf_hash(),
        ])->assertOK();

        $this->assertSame('Grupo Atualizado', setting('AuthGroups.groups')['novo']['title']);
        $this->assertContains('contas.editar', setting('AuthGroups.matrix')['novo']);
        $consultaAtualizada = $this->withSession()->get($url);
        $consultaAtualizada->assertOK();
        $grupoAtualizado = json_decode($consultaAtualizada->getJSON(), true)['data'];
        $this->assertSame('Grupo Atualizado', $grupoAtualizado['nome']);
        $this->assertSame('Grupo existente editado.', $grupoAtualizado['descricao']);
        $this->seeInDatabase('auth_groups_users', ['user_id' => $superadmin->id, 'group' => 'novo']);
        $this->seeInDatabase('eventos_auditoria', [
            'acao'       => 'editar_grupo',
            'entidade_id' => 'novo',
            'resultado'   => 'concluida',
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

    public function testMigracoesLegadasPreservamPermissoesEMembrosDoGrupoExistente(): void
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
    }

    private function comEsquemaLegado(callable $verificar): void
    {
        $remocao = new RemoveTabelasLegadasDeGrupos(Database::forge($this->db));
        $remocao->down();
        try {
            $verificar();
        } finally {
            $this->db->table('grupos_permissoes')->emptyTable();
            $this->db->table('grupos')->emptyTable();
            $remocao->up();
        }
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
        $this->assertSame(7, $json['recordsTotal']);
        $this->assertSame(7, $json['recordsFiltered']);
        $this->assertCount(7, $json['data']);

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
        $this->assertSame(7, $jsonNome['recordsTotal']);
        $this->assertSame(1, $jsonNome['recordsFiltered']);
        $this->assertSame('developer', $jsonNome['data'][0]['identificador']);

        $porDescricao = $this->actingAs($superadmin)->get(
            'admin/permissoes/listar?search[value]=vincula%20grupos'
        );
        $porDescricao->assertOK();
        $jsonDescricao = json_decode($porDescricao->getJSON(), true);
        $this->assertSame(1, $jsonDescricao['recordsFiltered']);
        $this->assertSame('admin', $jsonDescricao['data'][0]['identificador']);

        $paginado = $this->actingAs($superadmin)->get('admin/permissoes/listar?start=2&length=2');
        $paginado->assertOK();
        $jsonPaginado = json_decode($paginado->getJSON(), true);
        $this->assertSame(7, $jsonPaginado['recordsTotal']);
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
        $this->assertSame([], setting('AuthGroups.gruposInativos'));

        $this->seeInDatabase('eventos_auditoria', [
            'modulo'        => 'permissoes',
            'acao'          => 'reativar_grupo',
            'entidade_tipo' => 'grupo',
            'entidade_id'   => 'beta',
            'usuario_id'    => $operador->id,
            'resultado'     => 'concluida',
        ]);
    }

    public function testReativaGrupoLegadoERestauraPermissoesDosIntegrantes(): void
    {
        $this->comEsquemaLegado($this->verificarRestauracaoDePermissoesDoGrupoLegado(...));
    }

    private function verificarRestauracaoDePermissoesDoGrupoLegado(): void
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

    public function testNaoReativaGrupoLegadoComPermissaoForaDoEscopo(): void
    {
        $this->comEsquemaLegado($this->verificarRecusaDeReativacaoForaDoEscopo(...));
    }

    private function verificarRecusaDeReativacaoForaDoEscopo(): void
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
    public function testFalhaNaReativacaoMantemGrupoInativo(
        string $tabela,
        string $operacao,
        string $condicao,
    ): void {
        $operador = $this->criarUsuario('superadmin');
        setting('AuthGroups.gruposInativos', ['beta']);

        $tabela = $this->db->escapeIdentifiers($this->db->prefixTable($tabela));
        $this->db->query(
            "CREATE TRIGGER falha_reativar_grupo BEFORE $operacao ON $tabela $condicao "
            . "BEGIN SELECT RAISE(ABORT, 'falha'); END"
        );

        $resposta = $this->actingAs($operador)->withSession()->post('admin/permissoes/grupos/beta/reativar', [
            csrf_token() => csrf_hash(),
        ]);
        $resposta->assertStatus(500);
        $resposta->assertJSONFragment(['codigo' => 'GRUPO_REATIVACAO_INDISPONIVEL']);

        Services::resetSingle('settings');
        $this->assertSame(['beta'], setting('AuthGroups.gruposInativos'));
        $this->dontSeeInDatabase('eventos_auditoria', [
            'acao'        => 'reativar_grupo',
            'entidade_id' => 'beta',
            'resultado'   => 'concluida',
        ]);
    }

    /** @return array<string, array{string, string, string}> */
    public static function provedorFalhasDeReativacao(): array
    {
        return [
            'alteração do grupo'    => ['settings', 'UPDATE', "WHEN NEW.key = 'gruposInativos'"],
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

    public function testFalhaNaAuditoriaReverteEdicaoDeGrupo(): void
    {
        $operador = $this->criarUsuario('superadmin');
        $grupoAntes = setting('AuthGroups.groups')['beta'];
        $permissoesAntes = setting('AuthGroups.matrix')['beta'];

        $tabela = $this->db->escapeIdentifiers($this->db->prefixTable('eventos_auditoria'));
        $this->db->query(
            "CREATE TRIGGER falha_editar_grupo BEFORE INSERT ON $tabela WHEN NEW.acao = 'editar_grupo' "
            . "BEGIN SELECT RAISE(ABORT, 'falha'); END"
        );

        $resposta = $this->actingAs($operador)->withSession()->post('admin/permissoes/grupos/beta', [
            'nome'       => 'Grupo Atualizado',
            'permissoes' => ['contas.consultar'],
            csrf_token() => csrf_hash(),
        ]);
        $resposta->assertStatus(500);
        $resposta->assertJSONFragment(['codigo' => 'GRUPO_EDICAO_INDISPONIVEL']);

        Services::resetSingle('settings');
        $this->assertSame($grupoAntes, setting('AuthGroups.groups')['beta']);
        $this->assertSame($permissoesAntes, setting('AuthGroups.matrix')['beta']);
        $this->dontSeeInDatabase('eventos_auditoria', [
            'acao'        => 'editar_grupo',
            'entidade_id' => 'beta',
            'resultado'   => 'concluida',
        ]);
    }

    public function testAtualizacaoDeGrupoExigeAutenticacaoEPermissaoGruposEditar(): void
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
        $this->assertArrayNotHasKey('inexistente', setting('AuthGroups.groups'));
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
