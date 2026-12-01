<?php

declare(strict_types=1);

namespace Tests\Feature;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Models\UserModel;
use CodeIgniter\Shield\Test\AuthenticationTesting;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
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
        parent::tearDown();
    }

    public function testAcessoNegadoParaUsuarioDeslogado(): void
    {
        $this->get('admin/permissoes')->assertRedirectTo(route_to('login'));
        $this->get('admin/permissoes/listar')->assertRedirectTo(route_to('login'));
    }

    public function testAcessoNegadoParaUsuarioSemPermissaoAcessosAdministrar(): void
    {
        $usuarioComum = $this->criarUsuario('user');

        $resposta = $this->actingAs($usuarioComum)->withSession()->get('admin/permissoes');
        $resposta->assertRedirectTo(rtrim(site_url('/'), '/'));
        $resposta->assertSessionHas('error');
    }

    public function testListagemNegadaParaUsuarioSemPermissaoAcessosAdministrar(): void
    {
        $usuarioComum = $this->criarUsuario('user');

        $resposta = $this->actingAs($usuarioComum)->withSession()->get('admin/permissoes/listar');
        $resposta->assertRedirectTo(rtrim(site_url('/'), '/'));
        $resposta->assertSessionHas('error');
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

    public function testUsuarioSemPermissaoNaoAcessaPaginaCriarGrupo(): void
    {
        $comum = $this->criarUsuario('user');

        $resposta = $this->actingAs($comum)->withSession()->get('admin/permissoes/grupos/novo');
        $resposta->assertRedirectTo(rtrim(site_url('/'), '/'));
        $resposta->assertSessionHas('error');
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

    public function testCriarGrupoDesabilitaPermissoesQueOperadorNaoPossui(): void
    {
        $operador = $this->criarUsuario('user');
        $operador->addPermission('acessos.administrar');

        $resposta = $this->actingAs($operador)->withSession()->get('admin/permissoes/grupos/novo');
        $resposta->assertOK();

        $html = (string) $resposta->getBody();
        $this->assertStringContainsString('value="contas.criar"', $html);
        $this->assertStringContainsString('disabled aria-disabled="true"', $html);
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
    }

    public function testSalvarGrupoValidoRetornaAvisoSemGravarEnquantoPersistenciaPendente(): void
    {
        $superadmin = $this->criarUsuario('superadmin');

        $resposta = $this->actingAs($superadmin)->withSession()->post('admin/permissoes/grupos/novo', [
            'nome'       => 'Coordenador',
            'descricao'  => 'Coordenação de curso',
            'permissoes' => ['contas.consultar'],
            csrf_token() => csrf_hash(),
        ]);

        $resposta->assertRedirect();
        $resposta->assertSessionHas('warning');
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
        $this->assertSame(
            site_url('admin/permissoes/grupos/admin/editar'),
            $porSlug['admin']['destinos']['editar']
        );
        $this->assertSame(
            site_url('admin/permissoes/grupos/admin/integrantes'),
            $porSlug['admin']['destinos']['integrantes']
        );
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

    public function testVisitanteNaoAcessaPaginaDeEditarGrupo(): void
    {
        $this->get('admin/permissoes/grupos/admin/editar')->assertRedirectTo(route_to('login'));
        $this->get('admin/permissoes/grupos/admin')->assertRedirectTo(route_to('login'));
    }

    public function testUsuarioSemPermissaoNaoAcessaPaginaDeEditarGrupoNemEndpointsJson(): void
    {
        $comum = $this->criarUsuario('user');

        $pagina = $this->actingAs($comum)->withSession()->get('admin/permissoes/grupos/admin/editar');
        $pagina->assertRedirectTo(rtrim(site_url('/'), '/'));
        $pagina->assertSessionHas('error');

        $consulta = $this->withSession()->get('admin/permissoes/grupos/admin');
        $consulta->assertStatus(403);
        $jsonConsulta = json_decode($consulta->getJSON(), true);
        $this->assertFalse($jsonConsulta['sucesso']);
        $this->assertSame('permissao', $jsonConsulta['tipo']);

        $atualizacao = $this->withSession()
            ->withHeaders(['X-CSRF-TOKEN' => csrf_hash()])
            ->withBodyFormat('json')
            ->post('admin/permissoes/grupos/admin', [
                'nome'       => 'Novo nome',
                'descricao'  => 'Descrição',
                'permissoes' => [],
            ]);
        $atualizacao->assertStatus(403);
    }

    public function testSuperadminAbrePaginaEditarGrupoComComponentesReaproveitadosEConfiguracaoAjax(): void
    {
        $superadmin = $this->criarUsuario('superadmin');

        $resposta = $this->actingAs($superadmin)->withSession()->get('admin/permissoes/grupos/admin/editar');
        $resposta->assertOK();
        $resposta->assertSee('Editar grupo');
        $resposta->assertSee('Salvar alterações');
        $resposta->assertSee('Cancelar');
        $resposta->assertSee('Atenção aos integrantes:');
        $resposta->assertSee(
            'alterar as permissões deste grupo afeta imediatamente todos os usuários vinculados a ele.'
        );

        $html    = (string) $resposta->getBody();
        $urlAjax = site_url('admin/permissoes/grupos/admin');
        $this->assertStringContainsString('id="estado-carregando-grupo"', $html);
        $this->assertStringContainsString('id="estado-erro-consulta-grupo"', $html);
        $this->assertStringContainsString('id="form-grupo"', $html);
        $this->assertStringContainsString('data-modo="edicao"', $html);
        $this->assertStringContainsString('data-url-consulta="' . $urlAjax . '"', $html);
        $this->assertStringContainsString('data-url-salvar="' . $urlAjax . '"', $html);
        $this->assertStringContainsString('id="modal-sair-sem-salvar"', $html);
    }

    public function testConsultaJsonDeGrupoRetornaDadosAtuaisEOpcoesProtegidasOu404(): void
    {
        $superadmin = $this->criarUsuario('superadmin');

        $respostaAdmin = $this->actingAs($superadmin)->withSession()->get('admin/permissoes/grupos/admin');
        $respostaAdmin->assertOK();
        $this->assertStringContainsString(
            'no-store',
            $respostaAdmin->response()->getHeaderLine('Cache-Control')
        );

        $jsonAdmin = json_decode($respostaAdmin->getJSON(), true);
        $this->assertTrue($jsonAdmin['sucesso']);
        $this->assertSame('admin', $jsonAdmin['grupo']['identificador']);
        $this->assertSame('Administrador de contas', $jsonAdmin['grupo']['nome']);
        $this->assertFalse($jsonAdmin['grupo']['protegido']);
        $this->assertContains('contas.editar', $jsonAdmin['grupo']['permissoes_vinculadas']);
        $this->assertArrayHasKey('csrf', $jsonAdmin);

        $respostaSuper = $this->withSession()->get('admin/permissoes/grupos/superadmin');
        $respostaSuper->assertOK();
        $jsonSuper = json_decode($respostaSuper->getJSON(), true);
        $this->assertTrue($jsonSuper['grupo']['protegido']);
        $this->assertContains('nome', $jsonSuper['grupo']['campos_protegidos']);

        $respostaInexistente = $this->withSession()->get('admin/permissoes/grupos/grupo-inexistente');
        $respostaInexistente->assertStatus(404);
        $jsonInexistente = json_decode($respostaInexistente->getJSON(), true);
        $this->assertFalse($jsonInexistente['sucesso']);
        $this->assertSame('GRUPO_NAO_ENCONTRADO', $jsonInexistente['codigo']);
    }

    public function testAtualizacaoJsonValidaEntradaERetornaRespostaControladaComNovoCsrf(): void
    {
        $superadmin = $this->criarUsuario('superadmin');

        $invalida = $this->actingAs($superadmin)
            ->withSession()
            ->withHeaders(['X-CSRF-TOKEN' => csrf_hash()])
            ->withBodyFormat('json')
            ->post('admin/permissoes/grupos/admin', [
                'nome'       => 'ab',
                'descricao'  => 'Descrição preservada',
                'permissoes' => ['permissao.inexistente'],
            ]);

        $invalida->assertStatus(422);
        $jsonInvalida = json_decode($invalida->getJSON(), true);
        $this->assertFalse($jsonInvalida['sucesso']);
        $this->assertSame('DADOS_GRUPO_INVALIDOS', $jsonInvalida['codigo']);
        $this->assertArrayHasKey('nome', $jsonInvalida['erros']);
        $this->assertArrayHasKey('permissoes', $jsonInvalida['erros']);
        $this->assertArrayHasKey('csrf', $jsonInvalida);

        $valida = $this->withSession()
            ->withHeaders(['X-CSRF-TOKEN' => (string) $jsonInvalida['csrf']['hash']])
            ->withBodyFormat('json')
            ->post('admin/permissoes/grupos/admin', [
                'nome'       => 'Administrador de contas atualizado',
                'descricao'  => 'Nova descrição de teste',
                'permissoes' => ['contas.consultar', 'contas.editar'],
            ]);

        $valida->assertStatus(409);
        $jsonValida = json_decode($valida->getJSON(), true);
        $this->assertFalse($jsonValida['sucesso']);
        $this->assertSame('ATUALIZACAO_GRUPO_PENDENTE_INTEGRACAO', $jsonValida['codigo']);
        $this->assertArrayHasKey('csrf', $jsonValida);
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
