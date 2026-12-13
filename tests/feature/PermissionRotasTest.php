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

    private function limparSessao(): void
    {
        auth()->logout();
        $_SESSION = [];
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
        $this->limparSessao();
        $resposta = $this->actingAs($comum)->get('admin/permissoes-v2/grupos');

        $resposta->assertStatus(403);
        $resposta->assertJSONFragment(['sucesso' => false]);
    }

    public function testListarGruposEPermissoesComSucesso(): void
    {
        $admin = $this->criarConta('admin.lista', 'admin');
        $this->limparSessao();
        $rGrupos = $this->actingAs($admin)->get('admin/permissoes-v2/grupos');
        $rGrupos->assertStatus(200);
        $rGrupos->assertJSONFragment(['sucesso' => true]);
        $this->limparSessao();
        $rPermissoes = $this->actingAs($admin)->get('admin/permissoes-v2/permissoes');
        $rPermissoes->assertStatus(200);
        $rPermissoes->assertJSONFragment(['sucesso' => true]);
        $this->limparSessao();
        $rMatriz = $this->actingAs($admin)->get('admin/permissoes-v2/grupos-permissoes');
        $rMatriz->assertStatus(200);
        $rMatriz->assertJSONFragment(['sucesso' => true]);
    }

    public function testListarPermissoesDoGrupoValidoEInvalido(): void
    {
        $admin = $this->criarConta('admin.grupo', 'admin');
        $this->limparSessao();
        $rValido = $this->actingAs($admin)->get('admin/permissoes-v2/grupo-permissoes/horarios');
        $rValido->assertStatus(200);
        $rValido->assertJSONFragment(['sucesso' => true]);
        $this->limparSessao();
        $rInvalido = $this->actingAs($admin)->get('admin/permissoes-v2/grupo-permissoes/nao-existe');
        $rInvalido->assertStatus(400);
        $rInvalido->assertJSONFragment(['sucesso' => false]);
    }

    public function testListarGruposEPermissoesDoUsuarioValidoEInexistente(): void
    {
        $admin = $this->criarConta('admin.consulta.user', 'admin');
        $alvo = $this->criarConta('alvo.consulta.user', 'user');
        $alvo->addPermission('contas.consultar');
        $this->limparSessao();
        $ok = $this->actingAs($admin)->get("admin/permissoes-v2/usuarios/{$alvo->id}");
        $ok->assertStatus(200);
        $ok->assertJSONFragment([
        'sucesso'    => true,
        'tipo'       => 'sucesso',
        'codigo'     => 'OPERACAO_REALIZADA',
        'grupos'     => ['user'],
        'permissoes' => ['contas.consultar'],
        ]);
        $this->limparSessao();
        $naoEncontrado = $this->actingAs($admin)->get('admin/permissoes-v2/usuarios/999999');
        $naoEncontrado->assertStatus(404);
        $naoEncontrado->assertJSONFragment([
        'sucesso' => false,
        'tipo'    => 'nao_encontrado',
        'codigo'  => 'USUARIO_NAO_ENCONTRADO',
        ]);
    }

    public function testAtualizarGruposDoUsuarioViaPostEJson(): void
    {
        $admin = $this->criarConta('admin.grupos.ok', 'admin');
        $alvo = $this->criarConta('alvo.grupos.ok', 'user');
        $this->limparSessao();
        $postNormal = $this->actingAs($admin)
            ->withSession()
            ->post("admin/permissoes-v2/usuarios/{$alvo->id}/grupos", [
                'grupos'     => ['horarios', 'refeicoes'],
                csrf_token() => csrf_hash(),
            ]);

        $postNormal->assertStatus(200);
        $postNormal->assertJSONFragment([
            'sucesso' => true,
            'tipo'    => 'sucesso',
            'codigo'  => 'OPERACAO_REALIZADA',
            'grupos'  => ['horarios', 'refeicoes'],
        ]);
        $this->limparSessao();
        $postJson = $this->actingAs($admin)
            ->withSession()
            ->withHeaders(['X-CSRF-TOKEN' => csrf_hash()])
            ->withBodyFormat('json')
            ->post("admin/permissoes-v2/usuarios/{$alvo->id}/grupos", [
                'grupos' => ['user'],
            ]);

        $postJson->assertStatus(200);
        $postJson->assertJSONFragment([
            'sucesso' => true,
            'grupos'  => ['user'],
        ]);
    }

    public function testAtualizarGruposDescartaAvulsasDuplicadasERecusaInvalidos(): void
    {
        $superadmin = $this->criarConta('super.grupos.descarte', 'superadmin');
        $alvo = $this->criarConta('alvo.grupos.descarte', 'user');
        $alvo->addPermission('contas.consultar', 'contas.desativar');
        $this->limparSessao();
        $descarte = $this->actingAs($superadmin)
            ->withSession()
            ->post("admin/permissoes-v2/usuarios/{$alvo->id}/grupos", [
                'grupos'     => ['admin'],
                csrf_token() => csrf_hash(),
            ]);

        $descarte->assertStatus(200);
        $descarte->assertJSONFragment([
            'sucesso'             => true,
            'grupos'              => ['admin'],
            'avulsas_descartadas' => ['contas.consultar' => 'admin'],
        ]);
        $this->limparSessao();
        $invalido = $this->actingAs($superadmin)
            ->withSession()
            ->post("admin/permissoes-v2/usuarios/{$alvo->id}/grupos", [
                'grupos'     => ['grupo_inexistente'],
                csrf_token() => csrf_hash(),
            ]);

        $invalido->assertStatus(400);
        $invalido->assertJSONFragment([
            'sucesso' => false,
            'tipo'    => 'validacao',
            'codigo'  => 'DADOS_INVALIDOS',
        ]);
    }

    public function testAtualizarGruposRespeitaHierarquiaAutoedicaoESuperadmin(): void
    {
        $admin = $this->criarConta('admin.hierarquia', 'admin');
        $alvo = $this->criarConta('alvo.hierarquia', 'user');
        $outroSuper = $this->criarConta('super.protegido', 'superadmin');
        $this->limparSessao();
        $autoEdicao = $this->actingAs($admin)
            ->withSession()
            ->post("admin/permissoes-v2/usuarios/{$admin->id}/grupos", [
                'grupos'     => ['horarios'],
                csrf_token() => csrf_hash(),
            ]);
        $autoEdicao->assertStatus(403);
        $autoEdicao->assertJSONFragment([
            'sucesso' => false,
            'tipo'    => 'permissao',
            'codigo'  => 'PERMISSAO_NEGADA',
        ]);
        $this->limparSessao();
        $promoverAdmin = $this->actingAs($admin)
            ->withSession()
            ->post("admin/permissoes-v2/usuarios/{$alvo->id}/grupos", [
                'grupos'     => ['admin'],
                csrf_token() => csrf_hash(),
            ]);
        $promoverAdmin->assertStatus(403);
        $promoverAdmin->assertJSONFragment(['codigo' => 'PERMISSAO_NEGADA']);
        $this->limparSessao();
        $editarSuper = $this->actingAs($admin)
            ->withSession()
            ->post("admin/permissoes-v2/usuarios/{$outroSuper->id}/grupos", [
                'grupos'     => ['user'],
                csrf_token() => csrf_hash(),
            ]);
        $editarSuper->assertStatus(403);
        $editarSuper->assertJSONFragment(['codigo' => 'PERMISSAO_NEGADA']);
    }

    public function testAtualizarPermissoesDoUsuarioDescartaDuplicadasEValidaHierarquia(): void
    {
        $superadmin = $this->criarConta('super.perms', 'superadmin');
        $admin = $this->criarConta('admin.perms', 'admin');
        $alvo = $this->criarConta('alvo.perms', 'admin');
        $this->limparSessao();
        $okComDescarte = $this->actingAs($superadmin)
            ->withSession()
            ->withHeaders(['X-CSRF-TOKEN' => csrf_hash()])
            ->withBodyFormat('json')
            ->post("admin/permissoes-v2/usuarios/{$alvo->id}/permissoes", [
                'permissoes' => ['contas.consultar', 'contas.desativar'],
            ]);

        $okComDescarte->assertStatus(200);
        $okComDescarte->assertJSONFragment([
            'sucesso'             => true,
            'permissoes'          => ['contas.desativar'],
            'avulsas_descartadas' => ['contas.consultar' => 'admin'],
        ]);
        $this->limparSessao();
        $semHierarquia = $this->actingAs($admin)
            ->withSession()
            ->post("admin/permissoes-v2/usuarios/{$alvo->id}/permissoes", [
                'permissoes' => ['contas.desativar', 'contas.reativar'],
                csrf_token() => csrf_hash(),
            ]);

        $semHierarquia->assertStatus(403);
        $semHierarquia->assertJSONFragment([
            'sucesso' => false,
            'tipo'    => 'permissao',
            'codigo'  => 'PERMISSAO_NEGADA',
        ]);
    }

    public function testAtualizarPermissoesEGruposEmConjuntoEAtomico(): void
    {
        $superadmin = $this->criarConta('super.combo', 'superadmin');
        $admin = $this->criarConta('admin.combo', 'admin');
        $alvo = $this->criarConta('alvo.combo', 'user');
        $this->limparSessao();
        $ok = $this->actingAs($superadmin)
            ->withSession()
            ->withHeaders(['X-CSRF-TOKEN' => csrf_hash()])
            ->withBodyFormat('json')
            ->post("admin/permissoes-v2/usuarios/{$alvo->id}/grupos-permissoes", [
                'grupos'     => ['admin'],
                'permissoes' => ['contas.consultar', 'contas.desativar'],
            ]);

        $ok->assertStatus(200);
        $ok->assertJSONFragment([
            'sucesso'             => true,
            'grupos'              => ['admin'],
            'permissoes'          => ['contas.desativar'],
            'avulsas_descartadas' => ['contas.consultar' => 'admin'],
        ]);
        $this->limparSessao();
        $bloqueado = $this->actingAs($admin)
            ->withSession()
            ->post("admin/permissoes-v2/usuarios/{$alvo->id}/grupos-permissoes", [
                'grupos'     => ['horarios'],
                'permissoes' => ['contas.desativar'],
                csrf_token() => csrf_hash(),
            ]);

        $bloqueado->assertStatus(403);
        $bloqueado->assertJSONFragment(['codigo' => 'PERMISSAO_NEGADA']);
        $alvoRecarregado = auth()->getProvider()->findById($alvo->id);
        $this->assertSame(['admin'], $alvoRecarregado->getGroups());
    }
}
