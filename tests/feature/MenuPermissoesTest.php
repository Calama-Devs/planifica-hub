<?php

namespace Tests\Feature;

use CodeIgniter\Config\Factories;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Test\AuthenticationTesting;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Menu;
use Tests\Support\Traits\CriaContasTrait;

final class MenuPermissoesTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use AuthenticationTesting;
    use CriaContasTrait;

    protected $namespace = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetServices();
        Factories::injectMock('config', Menu::class, new Menu());
    }

    protected function tearDown(): void
    {
        Factories::injectMock('config', Menu::class, new Menu());
        parent::tearDown();
    }

    public function testExibeApenasItensPublicosParaPerfilSemPermissaoAdministrativa(): void
    {
        $usuarioComum = $this->criarUsuarioNoGrupo('user');

        $resposta = $this->actingAs($usuarioComum)->withSession()->get('/');

        $resposta->assertOK();
        $resposta->assertSee('Dashboard');
        $resposta->assertDontSee('Contas');
        $resposta->assertDontSee('Permissões');
        $resposta->assertDontSee('Permissões dos usuários');
        $resposta->assertDontSee('Acessos');
    }

    public function testExibeItemRestritoParaPerfilComPermissaoEfetiva(): void
    {
        $superadmin = $this->criarUsuarioNoGrupo('superadmin');

        $resposta = $this->actingAs($superadmin)->withSession()->get('admin/permissoes');

        $resposta->assertOK();
        $resposta->assertSee('Dashboard');
        $resposta->assertSee('Administração');
        $resposta->assertSee('Permissões');
    }

    public function testExibeItemRestritoQuandoUsuarioPossuiPermissaoDireta(): void
    {
        $usuario = $this->criarUsuarioNoGrupo('user');
        $usuario->addPermission('grupos.consultar');

        $resposta = $this->actingAs($usuario)->withSession()->get('admin/permissoes');

        $resposta->assertOK();
        $resposta->assertSee('Administração');
        $resposta->assertSee(url_to('permissoes.index'));
    }

    public function testExibeItemPermissoesDosUsuariosParaQuemConsultaGrupos(): void
    {
        $usuario = $this->criarUsuarioNoGrupo('user');
        $usuario->addPermission('grupos.consultar');

        $comPermissao = $this->actingAs($usuario)->withSession()->get('/');
        $comPermissao->assertOK();
        $comPermissao->assertSee('Permissões dos usuários');
        $comPermissao->assertSee(url_to('permissoes-v2.index'));
    }

    public function testDestacaItemAtivoCorrespondenteARotaAtual(): void
    {
        $superadmin = $this->criarUsuarioNoGrupo('superadmin');

        $resposta = $this->actingAs($superadmin)->withSession()->get('admin/permissoes');

        $resposta->assertOK();
        $itens = service('menu')->filtrarItensVisiveis($superadmin);

        $mapaAtivos = array_column($itens, 'ativo', 'titulo');

        $this->assertFalse($mapaAtivos['Dashboard'] ?? true);
        $this->assertTrue($mapaAtivos['Permissões'] ?? false);
    }

    public function testPaginaV2NaoDestacaItemLegadoDePermissoes(): void
    {
        $superadmin = $this->criarUsuarioNoGrupo('superadmin');

        $resposta = $this->actingAs($superadmin)->withSession()->get('admin/permissoes-v2');

        $resposta->assertOK();
        $mapaAtivos = array_column(service('menu')->filtrarItensVisiveis($superadmin), 'ativo', 'titulo');

        $this->assertTrue($mapaAtivos['Permissões dos usuários'] ?? false);
        $this->assertFalse($mapaAtivos['Permissões'] ?? true);
    }

    public function testNaoDuplicaCabecalhoDeCategoriaEmItensConsecutivos(): void
    {
        service('routes')->loadRoutes();
        $this->adicionarItemProtegidoAoMenu();
        $superadmin = $this->criarUsuarioNoGrupo('superadmin');

        $itens = service('menu')->filtrarItensVisiveis($superadmin);

        $categoriasRenderizadas = array_values(array_filter(
            array_column($itens, 'categoria'),
            static fn (?string $categoria): bool => $categoria === 'Administração'
        ));

        $this->assertCount(1, $categoriasRenderizadas);
    }

    public function testUrlDiretaContinuaProtegidaParaUsuarioSemPermissao(): void
    {
        $usuarioComum = $this->criarUsuarioNoGrupo('user');

        $resposta = $this->actingAs($usuarioComum)->withSession()->get('admin/permissoes');

        $resposta->assertRedirectTo(rtrim(site_url('/'), '/'));
        $resposta->assertSessionHas('error');
    }

    private function adicionarItemProtegidoAoMenu(): void
    {
        $menu = config(Menu::class);
        $menu->itens[] = [
            'categoria'   => 'Administração',
            'titulo'      => 'Contas',
            'rota'        => 'permissoes.index',
            'padraoAtivo' => 'contas*',
            'icone'       => 'mdi mdi-account-multiple text-warning',
            'permissao'   => 'acessos.administrar',
        ];
    }

    private function criarUsuarioNoGrupo(string $grupo): User
    {
        return $this->criarConta('menu.' . $grupo . '.' . uniqid(), $grupo);
    }
}
