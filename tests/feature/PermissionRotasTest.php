<?php

declare(strict_types=1);

namespace Tests\Feature;

use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Test\AuthenticationTesting;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\Mock\MockCache;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use Tests\Support\Traits\CriaContasTrait;

final class PermissionRotasTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use AuthenticationTesting;
    use CriaContasTrait;

    protected $namespace = null;

    private string $senha;

    protected function setUp(): void
    {
        $this->resetServices();
        parent::setUp();
        $_SESSION = [];

        // O limite de tentativas usa o cache: cada teste começa com o contador zerado e sem tocar o cache real.
        Services::injectMock('cache', new MockCache());
        $this->senha = 'Inicial@9' . bin2hex(random_bytes(16));
    }

    protected function tearDown(): void
    {
        if ($this->db->tableExists('eventos_auditoria')) {
            $this->db->table('eventos_auditoria')->emptyTable();
        }

        $_SESSION = [];
        parent::tearDown();
    }

    private function limparSessao(): void
    {
        auth()->logout();
        $_SESSION = [];
    }

    /**
     * Conta de operador com senha fictícia, usada na confirmação administrativa.
     *
     * @param list<string> $permissoesDiretas
     */
    private function criarOperador(string $username, ?string $grupo, array $permissoesDiretas = []): User
    {
        $operador = $this->criarConta($username, $grupo, $permissoesDiretas);
        $operador->createEmailIdentity(['email' => $username . '@example.com', 'password' => $this->senha]);

        return $operador;
    }

    /** @param array<string, mixed> $dados */
    private function enviar(User $operador, string $url, array $dados, ?string $senha = null): TestResponse
    {
        $this->limparSessao();

        return $this->actingAs($operador)
            ->withSession()
            ->post($url, $dados + [
                'senha_admin' => $senha ?? $this->senha,
                csrf_token()  => csrf_hash(),
            ]);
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

    public function testTelaExigePermissoesDeConsulta(): void
    {
        $admin = $this->criarConta('admin.tela', 'admin');
        $comum = $this->criarConta('comum.tela', 'user');
        $this->limparSessao();

        $permitido = $this->actingAs($admin)->get('admin/permissoes-v2');
        $permitido->assertStatus(200);
        $permitido->assertSee('Permissões dos usuários');
        $permitido->assertSee(url_to('permissoes-v2.usuarios.grupos', 999999999));
        $permitido->assertSee('id="tabela-usuarios"');
        $permitido->assertSee('id="tabela-grupos"');
        $permitido->assertSee('modal-confirmar-senha-admin');
        $this->assertMatchesRegularExpression('/class="nav-link active" id="aba-usuarios"/', $permitido->getBody());
        $this->limparSessao();

        $porGrupo = $this->actingAs($admin)->get('admin/permissoes-v2?visao=grupos');
        $porGrupo->assertStatus(200);
        $this->assertMatchesRegularExpression('/class="nav-link active" id="aba-grupos"/', $porGrupo->getBody());
        $this->assertDoesNotMatchRegularExpression('/class="nav-link active" id="aba-usuarios"/', $porGrupo->getBody());
        $this->limparSessao();

        $visaoInvalida = $this->actingAs($admin)->get('admin/permissoes-v2?visao=<script>');
        $visaoInvalida->assertStatus(200);
        $visaoInvalida->assertSee('data-visao="usuarios"');
        $this->limparSessao();

        $negado = $this->actingAs($comum)->get('admin/permissoes-v2');
        $negado->assertRedirect();
        $negado->assertDontSee('configuracao-permissoes');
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

    public function testAtualizarGruposDoUsuarioRegistraAuditoria(): void
    {
        $admin = $this->criarOperador('admin.grupos.ok', 'admin');
        $alvo = $this->criarConta('alvo.grupos.ok', 'user');

        $resposta = $this->enviar($admin, "admin/permissoes-v2/usuarios/{$alvo->id}/grupos", [
            'grupos' => ['horarios', 'refeicoes'],
        ]);

        $resposta->assertStatus(200);
        $this->assertStringContainsString('no-store', $resposta->response()->getHeaderLine('Cache-Control'));
        $resposta->assertJSONFragment([
            'sucesso' => true,
            'tipo'    => 'sucesso',
            'codigo'  => 'OPERACAO_REALIZADA',
            'grupos'  => ['horarios', 'refeicoes'],
        ]);
        $this->assertSame(['horarios', 'refeicoes'], $this->recarregar($alvo)->getGroups());

        $this->seeInDatabase('eventos_auditoria', [
            'modulo'        => 'permissoes',
            'acao'          => 'alterar_grupos_conta',
            'entidade_tipo' => 'conta',
            'entidade_id'   => (string) $alvo->id,
            'usuario_id'    => $admin->id,
            'resultado'     => 'concluida',
        ]);
        $evento = $this->db->table('eventos_auditoria')->get()->getRowArray();
        $this->assertStringContainsString('Grupos alterados de user para horarios, refeicoes.', $evento['descricao']);
        $this->assertStringNotContainsString($this->senha, $evento['descricao']);
        $this->assertNotNull($evento['created_at']);
    }

    public function testAlteracaoSemSenhaOuComSenhaIncorretaNaoGravaNada(): void
    {
        $admin = $this->criarOperador('admin.sem.senha', 'admin');
        $alvo = $this->criarConta('alvo.sem.senha', 'user');
        $url = "admin/permissoes-v2/usuarios/{$alvo->id}/grupos";

        $semSenha = $this->enviar($admin, $url, ['grupos' => ['horarios']], '');
        $semSenha->assertStatus(422);
        $semSenha->assertJSONFragment(['sucesso' => false, 'codigo' => 'CONFIRMACAO_INVALIDA']);

        $senhaErrada = $this->enviar($admin, $url, ['grupos' => ['horarios']], 'senha-incorreta');
        $senhaErrada->assertStatus(422);
        $senhaErrada->assertJSONFragment(['sucesso' => false, 'codigo' => 'CONFIRMACAO_INVALIDA']);
        $this->assertStringNotContainsString('senha-incorreta', $senhaErrada->getJSON());

        $this->assertSame(['user'], $this->recarregar($alvo)->getGroups());
        $this->assertSame(0, $this->db->table('eventos_auditoria')->countAllResults());
    }

    public function testSenhaNaUrlNaoEhAceita(): void
    {
        $admin = $this->criarOperador('admin.senha.url', 'admin');
        $alvo = $this->criarConta('alvo.senha.url', 'user');
        $this->limparSessao();

        $resposta = $this->actingAs($admin)
            ->withSession()
            ->post("admin/permissoes-v2/usuarios/{$alvo->id}/grupos?senha_admin=" . urlencode($this->senha), [
                'grupos'     => ['horarios'],
                csrf_token() => csrf_hash(),
            ]);

        $resposta->assertStatus(422);
        $this->assertSame(['user'], $this->recarregar($alvo)->getGroups());
    }

    public function testAtualizarGruposDescartaAvulsasDuplicadasERecusaInvalidos(): void
    {
        $superadmin = $this->criarOperador('super.grupos.descarte', 'superadmin');
        $alvo = $this->criarConta('alvo.grupos.descarte', 'user');
        $alvo->addPermission('contas.consultar', 'contas.desativar');

        $descarte = $this->enviar($superadmin, "admin/permissoes-v2/usuarios/{$alvo->id}/grupos", [
            'grupos' => ['admin'],
        ]);

        $descarte->assertStatus(200);
        $descarte->assertJSONFragment([
            'sucesso'             => true,
            'grupos'              => ['admin'],
            'avulsas_descartadas' => ['contas.consultar' => 'admin'],
            'mensagem'            => 'Permissões avulsas já concedidas pelos grupos do usuário foram descartadas.',
        ]);

        $invalido = $this->enviar($superadmin, "admin/permissoes-v2/usuarios/{$alvo->id}/grupos", [
            'grupos' => ['grupo_inexistente'],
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
        $admin = $this->criarOperador('admin.hierarquia', 'admin');
        $alvo = $this->criarConta('alvo.hierarquia', 'user');
        $outroSuper = $this->criarConta('super.protegido', 'superadmin');

        $autoEdicao = $this->enviar($admin, "admin/permissoes-v2/usuarios/{$admin->id}/grupos", [
            'grupos' => ['horarios'],
        ]);
        $autoEdicao->assertStatus(403);
        $autoEdicao->assertJSONFragment([
            'sucesso' => false,
            'tipo'    => 'permissao',
            'codigo'  => 'PERMISSAO_NEGADA',
        ]);

        $promoverAdmin = $this->enviar($admin, "admin/permissoes-v2/usuarios/{$alvo->id}/grupos", [
            'grupos' => ['admin'],
        ]);
        $promoverAdmin->assertStatus(403);
        $promoverAdmin->assertJSONFragment(['codigo' => 'PERMISSAO_NEGADA']);

        $editarSuper = $this->enviar($admin, "admin/permissoes-v2/usuarios/{$outroSuper->id}/grupos", [
            'grupos' => ['user'],
        ]);
        $editarSuper->assertStatus(403);
        $editarSuper->assertJSONFragment(['codigo' => 'PERMISSAO_NEGADA']);

        $this->assertSame(['user'], $this->recarregar($alvo)->getGroups());
        $this->assertSame(0, $this->db->table('eventos_auditoria')->countAllResults());
    }

    public function testUsuarioInexistenteRecebe404(): void
    {
        $admin = $this->criarOperador('admin.inexistente', 'admin');

        $resposta = $this->enviar($admin, 'admin/permissoes-v2/usuarios/999999/grupos', ['grupos' => ['user']]);

        $resposta->assertStatus(404);
        $resposta->assertJSONFragment(['codigo' => 'USUARIO_NAO_ENCONTRADO']);
    }

    public function testAtualizarPermissoesDoUsuarioDescartaDuplicadasEValidaHierarquia(): void
    {
        $superadmin = $this->criarOperador('super.perms', 'superadmin');
        $admin = $this->criarOperador('admin.perms', 'admin');
        $alvo = $this->criarConta('alvo.perms', 'admin');

        $okComDescarte = $this->enviar($superadmin, "admin/permissoes-v2/usuarios/{$alvo->id}/permissoes", [
            'permissoes' => ['contas.consultar', 'contas.desativar'],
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
        $this->assertSame([], $this->recarregar($alvo)->getPermissions());
        $this->seeInDatabase('eventos_auditoria', [
            'acao'        => 'alterar_permissoes_conta',
            'entidade_id' => (string) $alvo->id,
            'resultado'   => 'concluida',
        ]);

        $semHierarquia = $this->enviar($admin, "admin/permissoes-v2/usuarios/{$alvo->id}/permissoes", [
            'permissoes' => ['gerenciar.admin'],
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
        $superadmin = $this->criarOperador('super.combo', 'superadmin');
        $admin = $this->criarOperador('admin.combo', 'admin');
        $alvo = $this->criarConta('alvo.combo', 'user');

        $ok = $this->enviar($superadmin, "admin/permissoes-v2/usuarios/{$alvo->id}/grupos-permissoes", [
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
        $this->seeInDatabase('eventos_auditoria', ['acao' => 'alterar_grupos_permissoes_conta']);

        $bloqueado = $this->enviar($admin, "admin/permissoes-v2/usuarios/{$alvo->id}/grupos-permissoes", [
            'grupos'     => ['horarios'],
            'permissoes' => ['gerenciar.admin'],
        ]);

        $bloqueado->assertStatus(403);
        $bloqueado->assertJSONFragment(['codigo' => 'PERMISSAO_NEGADA']);
        $this->assertSame(['admin'], $this->recarregar($alvo)->getGroups());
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
        $this->assertSame((int) $superadmin->id, $dadosSuper['operador_id']);
        $this->assertTrue($dadosSuper['pode_remover_grupo_gerenciado']);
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
        $this->assertTrue($dadosAdmin['pode_remover_grupo_gerenciado']);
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
        $this->assertFalse($dadosGerente['pode_remover_grupo_gerenciado']);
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
        $admin = $this->criarOperador('admin.autoinclui', 'admin');
        $alvo = $this->criarConta('alvo.autoinclui', 'user');

        $resposta = $this->enviar($admin, "admin/permissoes-v2/usuarios/{$alvo->id}/permissoes", [
            'permissoes' => ['gerenciar.horarios'],
        ]);

        $resposta->assertStatus(200);
        $alvoRecarregado = $this->recarregar($alvo);
        $this->assertContains('horarios', $alvoRecarregado->getGroups());
        $this->assertContains('gerenciar.horarios', $alvoRecarregado->getPermissions());
    }

    public function testRemoverGrupoDeQuemTemGerenciarBloqueiaNaoAdminECascateiaParaAdmin(): void
    {
        $admin = $this->criarOperador('admin.cascata', 'admin');
        $gerente = $this->criarOperador('gerente.cascata', 'horarios', [
            'grupos.consultar',
            'grupos.atribuir',
            'contas.consultar',
            'gerenciar.horarios',
        ]);
        $alvo = $this->criarConta('alvo.cascata', 'horarios', ['gerenciar.horarios']);

        $bloqueado = $this->enviar($gerente, "admin/permissoes-v2/usuarios/{$alvo->id}/grupos", [
            'grupos' => ['user'],
        ]);

        $bloqueado->assertStatus(403);
        $bloqueado->assertJSONFragment(['codigo' => 'PERMISSAO_NEGADA']);

        $ok = $this->enviar($admin, "admin/permissoes-v2/usuarios/{$alvo->id}/grupos", [
            'grupos' => ['user'],
        ]);

        $ok->assertStatus(200);
        $alvoRecarregado = $this->recarregar($alvo);
        $this->assertSame(['user'], $alvoRecarregado->getGroups());
        $this->assertNotContains('gerenciar.horarios', $alvoRecarregado->getPermissions());
    }
}
