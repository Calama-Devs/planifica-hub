<?php

declare(strict_types=1);

namespace Tests\Feature;

use CodeIgniter\Shield\Test\AuthenticationTesting;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Traits\CriaContasTrait;

final class PermissionRotasTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use AuthenticationTesting;
    use CriaContasTrait;

    protected $namespace = null;

    protected function setUp(): void
    {
        $this->resetServices();
        parent::setUp();
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        parent::tearDown();
    }

    public function testDeslogadoRecebe302Json(): void
    {
        $resposta = $this->get('admin/permissoes-v2/grupos');

        $resposta->assertStatus(302);
        $resposta->assertRedirectTo(route_to('login'));
    }

    public function testSemPermissaoRecebe403Json(): void
    {
        $comum = $this->criarConta('comum.teste', 'user');

        $resposta = $this->actingAs($comum)->get('admin/permissoes-v2/grupos');

        $resposta->assertStatus(403);
        $resposta->assertJSONFragment(['sucesso' => false]);
    }

    public function testListarGruposEPermissoesComSucesso(): void
    {
        $admin = $this->criarConta('admin.lista', 'admin');

        $rGrupos = $this->actingAs($admin)->get('admin/permissoes-v2/grupos');
        $rGrupos->assertStatus(200);
        $rGrupos->assertJSONFragment(['sucesso' => true]);

        $rPermissoes = $this->actingAs($admin)->get('admin/permissoes-v2/permissoes');
        $rPermissoes->assertStatus(200);
        $rPermissoes->assertJSONFragment(['sucesso' => true]);

        $rMatriz = $this->actingAs($admin)->get('admin/permissoes-v2/grupos-permissoes');
        $rMatriz->assertStatus(200);
        $rMatriz->assertJSONFragment(['sucesso' => true]);
    }

    public function testListarPermissoesDoGrupoValidoEInvalido(): void
    {
        $admin = $this->criarConta('admin.grupo', 'admin');

        $rValido = $this->actingAs($admin)->get('admin/permissoes-v2/grupo-permissoes/horarios');
        $rValido->assertStatus(200);
        $rValido->assertJSONFragment(['sucesso' => true]);

        $rInvalido = $this->actingAs($admin)->get('admin/permissoes-v2/grupo-permissoes/nao-existe');
        $rInvalido->assertStatus(400);
        $rInvalido->assertJSONFragment(['sucesso' => false]);
    }
}
