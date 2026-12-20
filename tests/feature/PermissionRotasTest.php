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
        $this->db->query('DROP TRIGGER IF EXISTS falha_auditoria_acessos');
        // A migration da auditoria bloqueia o rollback enquanto houver eventos gravados.
        $this->db->table('eventos_auditoria')->emptyTable();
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
    }

    public function testListarUsuariosComSucesso(): void
    {
        $admin = $this->criarConta('admin.consulta.user', 'admin');
        $alvo = $this->criarConta('alvo.consulta.user', 'user');
        $alvo->addPermission('contas.consultar');
        $this->limparSessao();

        $resposta = $this->actingAs($admin)->get('admin/permissoes-v2/usuarios');
        $resposta->assertStatus(200);
        $resposta->assertJSONFragment([
            'sucesso' => true,
            'tipo'    => 'sucesso',
            'codigo'  => 'OPERACAO_REALIZADA',
        ]);

        $dados = json_decode($resposta->getJSON(), true);
        $this->assertArrayHasKey('usuarios', $dados);
        $this->assertNotEmpty($dados['usuarios']);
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
                'permissoes' => ['contas.consultar','contas.desativar'],
            ]);

        $okComDescarte->assertStatus(200);
        $okComDescarte->assertJSONFragment([
            'sucesso'             => true,
            'permissoes'          => [],
            'avulsas_descartadas' => [
                'contas.consultar' => 'admin',
                'contas.desativar' => 'admin',
            ],
        ]);
        $this->limparSessao();
        $semHierarquia = $this->actingAs($admin)
            ->withSession()
            ->post("admin/permissoes-v2/usuarios/{$alvo->id}/permissoes", [
                'permissoes' => ['gerenciar.admin'],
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
            'permissoes'          => [],
            'avulsas_descartadas' => [
                'contas.consultar' => 'admin',
                'contas.desativar' => 'admin',
            ],
        ]);
        $this->limparSessao();
        $bloqueado = $this->actingAs($admin)
            ->withSession()
            ->post("admin/permissoes-v2/usuarios/{$alvo->id}/grupos-permissoes", [
                'grupos'     => ['horarios'],
                'permissoes' => ['gerenciar.admin'],
                csrf_token() => csrf_hash(),
            ]);

        $bloqueado->assertStatus(403);
        $bloqueado->assertJSONFragment(['codigo' => 'PERMISSAO_NEGADA']);
        $alvoRecarregado = auth()->getProvider()->findById($alvo->id);
        $this->assertSame(['admin'], $alvoRecarregado->getGroups());
    }

    public function testListarPoderesDoOperadorPorNivel(): void
    {
        $deslogado = $this->get('admin/permissoes-v2/poderes');
        $deslogado->assertStatus(302);

        $semPermissao = $this->criarConta('sem.poderes', 'user');
        $this->actingAs($semPermissao)->get('admin/permissoes-v2/poderes')->assertStatus(403);
        $this->limparSessao();

        $superadmin = $this->criarConta('super.poderes', 'superadmin');
        $respSuper = $this->actingAs($superadmin)->get('admin/permissoes-v2/poderes');
        $respSuper->assertStatus(200);
        $dadosSuper = json_decode($respSuper->getJSON(), true);
        $this->assertNotContains('superadmin', $dadosSuper['grupos_alterar']);
        $this->assertContains('admin', $dadosSuper['grupos_alterar']);
        $this->assertContains('horarios', $dadosSuper['grupos_alterar']);
        $this->assertNotContains('gerenciar.admin', $dadosSuper['permissoes_alterar']);
        $this->assertContains('gerenciar.horarios', $dadosSuper['permissoes_alterar']);
        $this->limparSessao();

        $admin = $this->criarConta('admin.poderes', 'admin');
        $respAdmin = $this->actingAs($admin)->get('admin/permissoes-v2/poderes');
        $respAdmin->assertStatus(200);
        $dadosAdmin = json_decode($respAdmin->getJSON(), true);
        $this->assertNotContains('superadmin', $dadosAdmin['grupos_alterar']);
        $this->assertNotContains('admin', $dadosAdmin['grupos_alterar']);
        $this->assertContains('horarios', $dadosAdmin['grupos_alterar']);
        $this->assertNotContains('gerenciar.admin', $dadosAdmin['permissoes_alterar']);
        $this->assertContains('contas.consultar', $dadosAdmin['permissoes_alterar']);
        $this->limparSessao();

        $gerenteHorarios = $this->criarConta('gerente.poderes', 'horarios', [
            'grupos.consultar',
            'permissoes.consultar',
            'gerenciar.horarios',
        ]);
        $respGerente = $this->actingAs($gerenteHorarios)->get('admin/permissoes-v2/poderes');
        $respGerente->assertStatus(200);
        $dadosGerente = json_decode($respGerente->getJSON(), true);
        $this->assertSame(['horarios'], $dadosGerente['grupos_alterar']);
        $this->limparSessao();

        $somenteLeitura = $this->criarConta('leitura.poderes', 'user', [
            'grupos.consultar',
            'permissoes.consultar',
        ]);
        $respLeitura = $this->actingAs($somenteLeitura)->get('admin/permissoes-v2/poderes');
        $respLeitura->assertStatus(200);
        $dadosLeitura = json_decode($respLeitura->getJSON(), true);
        $this->assertSame([], $dadosLeitura['grupos_alterar']);
        $this->assertSame([], $dadosLeitura['permissoes_alterar']);
    }

    public function testDarGerenciarGrupoIncluiNoGrupoAutomaticamente(): void
    {
        $admin = $this->criarConta('admin.autoinclui', 'admin');
        $alvo = $this->criarConta('alvo.autoinclui', 'user');
        $this->limparSessao();

        $resposta = $this->actingAs($admin)
            ->withSession()
            ->withHeaders(['X-CSRF-TOKEN' => csrf_hash()])
            ->withBodyFormat('json')
            ->post("admin/permissoes-v2/usuarios/{$alvo->id}/permissoes", [
                'permissoes' => ['gerenciar.horarios'],
            ]);

        $resposta->assertStatus(200);
        $alvoRecarregado = auth()->getProvider()->findById($alvo->id);
        $this->assertContains('horarios', $alvoRecarregado->getGroups());
        $this->assertContains('gerenciar.horarios', $alvoRecarregado->getPermissions());
    }

    public function testRemoverGrupoDeQuemTemGerenciarBloqueiaNaoAdminECascateiaParaAdmin(): void
    {
        $admin = $this->criarConta('admin.cascata', 'admin');
        $gerente = $this->criarConta('gerente.cascata', 'horarios', [
            'grupos.consultar',
            'grupos.atribuir',
            'contas.consultar',
            'gerenciar.horarios',
        ]);
        $alvo = $this->criarConta('alvo.cascata', 'horarios', ['gerenciar.horarios']);
        $this->limparSessao();

        $bloqueado = $this->actingAs($gerente)
            ->withSession()
            ->withHeaders(['X-CSRF-TOKEN' => csrf_hash()])
            ->withBodyFormat('json')
            ->post("admin/permissoes-v2/usuarios/{$alvo->id}/grupos", [
                'grupos' => ['user'],
            ]);

        $bloqueado->assertStatus(403);
        $bloqueado->assertJSONFragment(['codigo' => 'PERMISSAO_NEGADA']);
        $this->limparSessao();

        $ok = $this->actingAs($admin)
            ->withSession()
            ->withHeaders(['X-CSRF-TOKEN' => csrf_hash()])
            ->withBodyFormat('json')
            ->post("admin/permissoes-v2/usuarios/{$alvo->id}/grupos", [
                'grupos' => ['user'],
            ]);

        $ok->assertStatus(200);
        $alvoRecarregado = auth()->getProvider()->findById($alvo->id);
        $this->assertSame(['user'], $alvoRecarregado->getGroups());
        $this->assertNotContains('gerenciar.horarios', $alvoRecarregado->getPermissions());
    }

    public function testAlteracaoDeGruposEPermissoesRegistraAuditoria(): void
    {
        $superadmin = $this->criarConta('super.auditoria.acessos', 'superadmin');
        $alvo = $this->criarConta('alvo.auditoria.acessos', 'user');
        $this->limparSessao();

        $this->actingAs($superadmin)
            ->withSession()
            ->withHeaders(['X-CSRF-TOKEN' => csrf_hash()])
            ->withBodyFormat('json')
            ->post("admin/permissoes-v2/usuarios/{$alvo->id}/grupos-permissoes", [
                'grupos'     => ['horarios', 'user'],
                'permissoes' => ['contas.consultar'],
            ])
            ->assertStatus(200);

        $this->seeInDatabase('eventos_auditoria', [
            'modulo'        => 'permissoes',
            'acao'          => 'alterar_grupos_conta',
            'entidade_tipo' => 'conta',
            'entidade_id'   => (string) $alvo->id,
            'usuario_id'    => $superadmin->id,
            'descricao'     => 'Grupos alterados de [user] para [horarios, user].',
            'resultado'     => 'concluida',
        ]);
        $this->seeInDatabase('eventos_auditoria', [
            'acao'        => 'alterar_permissoes_conta',
            'entidade_id' => (string) $alvo->id,
            'descricao'   => 'Permissões avulsas alteradas de [] para [contas.consultar].',
        ]);
    }

    public function testAlteracaoSemMudancaNaoGeraEvento(): void
    {
        $admin = $this->criarConta('admin.sem.mudanca', 'admin');
        $alvo = $this->criarConta('alvo.sem.mudanca', 'user');
        $this->limparSessao();

        $this->actingAs($admin)
            ->withSession()
            ->withHeaders(['X-CSRF-TOKEN' => csrf_hash()])
            ->withBodyFormat('json')
            ->post("admin/permissoes-v2/usuarios/{$alvo->id}/grupos", ['grupos' => ['user']])
            ->assertStatus(200);

        $this->seeNumRecords(0, 'eventos_auditoria', []);
    }

    public function testFalhaNaAuditoriaDesfazAAlteracaoDeGrupos(): void
    {
        $admin = $this->criarConta('admin.falha.auditoria', 'admin');
        $alvo = $this->criarConta('alvo.falha.auditoria', 'user');
        $this->limparSessao();

        $tabela = $this->db->escapeIdentifiers($this->db->prefixTable('eventos_auditoria'));
        $this->db->query(
            'CREATE TRIGGER falha_auditoria_acessos BEFORE INSERT ON ' . $tabela
            . " BEGIN SELECT RAISE(ABORT, 'falha de auditoria'); END",
        );

        $resposta = $this->actingAs($admin)
            ->withSession()
            ->withHeaders(['X-CSRF-TOKEN' => csrf_hash()])
            ->withBodyFormat('json')
            ->post("admin/permissoes-v2/usuarios/{$alvo->id}/grupos", ['grupos' => ['horarios']]);

        $resposta->assertStatus(500);
        $resposta->assertJSONFragment(['sucesso' => false, 'tipo' => 'inesperado', 'codigo' => 'ERRO_INTERNO']);
        $this->assertSame(['user'], auth()->getProvider()->findById($alvo->id)->getGroups());
    }
}
