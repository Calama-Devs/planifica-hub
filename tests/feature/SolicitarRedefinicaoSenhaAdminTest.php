<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\IdentidadeRecuperacaoModel;
use App\Services\RedefinirSenhaService;
use CodeIgniter\Config\Services;
use CodeIgniter\Email\Email;
use CodeIgniter\I18n\Time;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Models\UserModel;
use CodeIgniter\Shield\Test\AuthenticationTesting;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\ConfirmacaoAdministrativa;
use Tests\Support\Traits\CriaContasTrait;

final class SolicitarRedefinicaoSenhaAdminTest extends CIUnitTestCase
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
        cache()->clean();
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        cache()->clean();
        $this->db->query('DROP TRIGGER IF EXISTS falha_auditoria_token');
        $this->db->table('eventos_auditoria')->emptyTable();
        parent::tearDown();
    }

    private function endpointParaUsuario(int $alvoId): string
    {
        return "admin/acessos/{$alvoId}/solicitar-redefinicao-senha";
    }

    private function criarOperadorComSenha(string $username, string $senha): User
    {
        $usuarios = model(UserModel::class);
        $usuarios->save(new User([
            'username' => $username,
            'email'    => $username . '@example.test',
            'password' => $senha,
            'active'   => 1,
        ]));

        /** @var User $admin */
        $admin = $usuarios->findById($usuarios->getInsertID());
        $admin->addGroup('admin');
        $admin->addPermission('contas.redefinir_senha');

        return $admin;
    }

    private function criarUsuarioAlvo(string $username, string $email, int $active = 1): User
    {
        $usuarios = model(UserModel::class);
        $usuarios->save(new User([
            'username' => $username,
            'email'    => $email,
            'password' => 'SenhaAlvo@123',
            'active'   => $active,
        ]));

        /** @var User $alvo */
        $alvo = $usuarios->findById($usuarios->getInsertID());
        $alvo->addGroup('user');

        return $alvo;
    }

    private function simularEnvioDeEmail(bool $enviado = true): void
    {
        $email = $this->createMock(Email::class);

        foreach (['setMailType', 'setFrom', 'setTo', 'setSubject', 'setMessage', 'clear'] as $metodo) {
            $email->method($metodo)->willReturnSelf();
        }

        $email->method('send')->willReturn($enviado);

        Services::injectMock('email', $email);
    }

    private function solicitarComoOperador(User $admin, User $alvo): TestResponse
    {
        $this->simularEnvioDeEmail();

        return $this->actingAs($admin)
            ->withSession()
            ->post($this->endpointParaUsuario((int) $alvo->id), [
                csrf_token()  => csrf_hash(),
                'senha_admin' => 'SenhaCorreta@123',
            ]);
    }

    /** @return array<string, mixed> */
    private function tokenEmitidoPara(User $alvo): array
    {
        $linha = $this->db->table('auth_identities')
            ->where('user_id', $alvo->id)
            ->where('type', IdentidadeRecuperacaoModel::TIPO_TOKEN)
            ->get()
            ->getRowArray();

        $this->assertNotNull($linha, 'A solicitação administrativa deveria ter emitido um token.');

        return $linha;
    }

    public function testSenhaAdministradorInvalidaRetornaErroERenovaCsrf(): void
    {
        $admin = $this->criarOperadorComSenha('admin.senha.invalida', 'SenhaCorreta@123');
        $alvo  = $this->criarConta('alvo.senha.invalida', 'user');

        $resultado = $this->actingAs($admin)
            ->withSession()
            ->post($this->endpointParaUsuario((int) $alvo->id), [
                csrf_token()  => csrf_hash(),
                'senha_admin' => 'SenhaErrada@999',
            ]);

        $resultado->assertStatus(422);
        $json = json_decode((string) $resultado->getJSON(), true);

        $this->assertIsArray($json);
        $this->assertFalse($json['sucesso'] ?? true);
        $this->assertNotEmpty($json['csrf']['hash'] ?? null);
    }

    public function testOperadorSemPermissaoRetorna403(): void
    {
        $usuarios = model(UserModel::class);
        $usuarios->save(new User([
            'username' => 'sem.permissao',
            'email'    => 'sem.permissao@example.test',
            'password' => 'SenhaCorreta@123',
            'active'   => 1,
        ]));

        /** @var User $semPermissao */
        $semPermissao = $usuarios->findById($usuarios->getInsertID());
        $semPermissao->addGroup('user');

        $alvo = $this->criarConta('alvo.sem.permissao', 'user');

        $resposta = $this->actingAs($semPermissao)
            ->withSession()
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->post($this->endpointParaUsuario((int) $alvo->id), [
                csrf_token()  => csrf_hash(),
                'senha_admin' => 'SenhaCorreta@123',
            ]);

        $resposta->assertStatus(403);

        $this->dontSeeInDatabase('auth_identities', [
            'user_id' => $alvo->id,
            'type'    => 'magic-link',
        ]);
    }

    public function testSuperadminNaoPodeSolicitarRedefinicaoDaPropriaSenha(): void
    {
        $superadmin = $this->criarOperadorComSenha(
            'superadmin.propria.senha',
            'SenhaCorreta@123'
        );
        $superadmin->addGroup('superadmin');

        $resposta = $this->actingAs($superadmin)
            ->withSession()
            ->post($this->endpointParaUsuario((int) $superadmin->id), [
                csrf_token()  => csrf_hash(),
                'senha_admin' => 'SenhaCorreta@123',
            ]);

        $resposta->assertStatus(422);

        $json = json_decode((string) $resposta->getJSON(), true);

        $this->assertIsArray($json);
        $this->assertFalse($json['sucesso'] ?? true);
        $this->assertSame(
            'SUPERADMIN_REDEFINICAO_PROPRIA_CONTA',
            $json['codigo'] ?? null
        );
        $this->assertNotEmpty($json['csrf']['hash'] ?? null);

        $this->dontSeeInDatabase('auth_identities', [
            'user_id' => $superadmin->id,
            'type'    => \App\Models\IdentidadeRecuperacaoModel::TIPO_TOKEN,
        ]);
    }

    public function testContaAlvoInativaRetorna422(): void
    {
        $admin = $this->criarOperadorComSenha('admin.alvo.inativo', 'SenhaCorreta@123');
        $alvo  = $this->criarUsuarioAlvo('alvo.inativo', 'inativo@example.test', 0);

        $resposta = $this->actingAs($admin)
            ->withSession()
            ->post($this->endpointParaUsuario((int) $alvo->id), [
                csrf_token()  => csrf_hash(),
                'senha_admin' => 'SenhaCorreta@123',
            ]);

        $resposta->assertStatus(422);
        $json = json_decode((string) $resposta->getJSON(), true);

        $this->assertIsArray($json);
        $this->assertFalse($json['sucesso'] ?? true);
        $this->assertNotEmpty($json['csrf']['hash'] ?? null);
    }

    public function testExcessoTentativasBloqueiaAposMaxTentativas(): void
    {
        $config = config(ConfirmacaoAdministrativa::class);
        $admin  = $this->criarOperadorComSenha(
            'admin.limite.tentativas',
            'SenhaCorreta@123'
        );
        $alvo = $this->criarConta('alvo.limite.tentativas', 'user');

        $this->actingAs($admin);

        for ($i = 0; $i < $config->maxTentativas; $i++) {
            $this->withSession()
                ->post($this->endpointParaUsuario((int) $alvo->id), [
                    csrf_token()  => csrf_hash(),
                    'senha_admin' => 'SenhaErrada@999',
                ]);
        }

        // Após atingir o limite, a próxima tentativa deve ser bloqueada.
        $bloqueado = $this->withSession()
            ->post($this->endpointParaUsuario((int) $alvo->id), [
                csrf_token()  => csrf_hash(),
                'senha_admin' => 'SenhaCorreta@123',
            ]);

        $bloqueado->assertStatus(429);

        $json = json_decode((string) $bloqueado->getJSON(), true);

        $this->assertIsArray($json);
        $this->assertFalse($json['sucesso'] ?? true);
        $this->assertNotEmpty($json['csrf']['hash'] ?? null);
    }

    public function testFalhaNoEnvioDeEmailRetornaErroSemSucessoFalso(): void
    {
        $admin = $this->criarOperadorComSenha('admin.falha.email', 'SenhaCorreta@123');
        $alvo  = $this->criarConta('alvo.falha.email', 'user');

        $this->simularEnvioDeEmail(false);

        $resultado = $this->actingAs($admin)
            ->withSession()
            ->post($this->endpointParaUsuario((int) $alvo->id), [
                csrf_token()  => csrf_hash(),
                'senha_admin' => 'SenhaCorreta@123',
            ]);

        $json = json_decode((string) $resultado->getJSON(), true);

        $this->assertIsArray($json);
        $this->assertFalse($json['sucesso'] ?? true);
        $this->assertNotEmpty($json['csrf']['hash'] ?? null);
    }

    public function testSolicitacaoValidaRetorna200SemExporSegredo(): void
    {
        $admin = $this->criarOperadorComSenha('admin.sucesso', 'SenhaCorreta@123');
        $alvo  = $this->criarUsuarioAlvo('alvo.sucesso', 'alvo.sucesso@example.test', 1);

        $this->simularEnvioDeEmail();

        $resposta = $this->actingAs($admin)
            ->withSession()
            ->post($this->endpointParaUsuario((int) $alvo->id), [
                csrf_token()  => csrf_hash(),
                'senha_admin' => 'SenhaCorreta@123',
            ]);

        $resposta->assertStatus(200);
        $json = json_decode((string) $resposta->getJSON(), true);

        $this->assertIsArray($json);
        $this->assertTrue($json['sucesso'] ?? false);
        $this->assertNotEmpty($json['csrf']['hash'] ?? null);
        $this->assertArrayNotHasKey('token', $json);
        $this->assertArrayNotHasKey('senha', $json);
    }

    public function testLimitePorAlvoRetorna429AposRepeticoesNaJanela(): void
    {
        $admin = $this->criarOperadorComSenha('admin.limite.alvo', 'SenhaCorreta@123');
        $alvo  = $this->criarUsuarioAlvo('alvo.limite.alvo', 'alvo.limite.alvo@example.test', 1);

        $this->simularEnvioDeEmail();

        // O limite vem do próprio serviço, para o teste acompanhar a regra real
        $limiteAlvo = RedefinirSenhaService::LIMITE_SOLICITACOES_POR_ALVO;

        $this->actingAs($admin);

        for ($i = 0; $i < $limiteAlvo; $i++) {
            $this->withSession()
                ->post($this->endpointParaUsuario((int) $alvo->id), [
                    csrf_token()  => csrf_hash(),
                    'senha_admin' => 'SenhaCorreta@123',
                ]);
        }

        $excedido = $this->withSession()
            ->post($this->endpointParaUsuario((int) $alvo->id), [
                csrf_token()  => csrf_hash(),
                'senha_admin' => 'SenhaCorreta@123',
            ]);

        $excedido->assertStatus(429);
        $json = json_decode((string) $excedido->getJSON(), true);

        $this->assertIsArray($json);
        $this->assertFalse($json['sucesso'] ?? true);
        $this->assertSame('LIMITE_SOLICITACOES_EXCEDIDO', $json['codigo'] ?? null);
        $this->assertNotEmpty($json['csrf']['hash'] ?? null);

        $this->seeInDatabase('eventos_auditoria', [
            'acao'        => 'solicitar_redefinicao_senha_admin',
            'usuario_id'  => $admin->id,
            'entidade_id' => (string) $alvo->id,
            'resultado'   => 'recusada',
        ]);
    }

    public function testSolicitacaoValidaGravaAuditoriaComOperadorAlvoEResultado(): void
    {

        $admin = $this->criarOperadorComSenha('admin.auditoria', 'SenhaCorreta@123');
        $alvo  = $this->criarUsuarioAlvo('alvo.auditoria', 'alvo.auditoria@example.test', 1);

        $this->solicitarComoOperador($admin, $alvo)->assertStatus(200);

        $this->seeInDatabase('eventos_auditoria', [
        'acao'          => 'solicitar_redefinicao_senha_admin',
        'usuario_id'    => $admin->id,
        'entidade_tipo' => 'conta',
        'entidade_id'   => (string) $alvo->id,
        'resultado'     => 'concluida',
        ]);
    }

    public function testContaAlvoInativaGravaAuditoriaRecusada(): void
    {
        $admin = $this->criarOperadorComSenha('admin.audit.inativo', 'SenhaCorreta@123');
        $alvo  = $this->criarUsuarioAlvo('alvo.audit.inativo', 'audit.inativo@example.test', 0);

        $this->actingAs($admin)
        ->withSession()
        ->post($this->endpointParaUsuario((int) $alvo->id), [
            csrf_token()  => csrf_hash(),
            'senha_admin' => 'SenhaCorreta@123',
        ])
        ->assertStatus(422);

        $this->seeInDatabase('eventos_auditoria', [
        'acao'        => 'solicitar_redefinicao_senha_admin',
        'usuario_id'  => $admin->id,
        'entidade_id' => (string) $alvo->id,
        'resultado'   => 'recusada',
        ]);
    }

    public function testFalhaNoEnvioGravaAuditoriaDeErro(): void
    {

        $admin = $this->criarOperadorComSenha('admin.audit.erro', 'SenhaCorreta@123');
        $alvo  = $this->criarUsuarioAlvo('alvo.audit.erro', 'audit.erro@example.test', 1);

        $this->simularEnvioDeEmail(false);

        $this->actingAs($admin)
        ->withSession()
        ->post($this->endpointParaUsuario((int) $alvo->id), [
            csrf_token()  => csrf_hash(),
            'senha_admin' => 'SenhaCorreta@123',
        ]);

        $this->seeInDatabase('eventos_auditoria', [
        'acao'        => 'solicitar_redefinicao_senha_admin',
        'usuario_id'  => $admin->id,
        'entidade_id' => (string) $alvo->id,
        'descricao'   => 'Falha ao enviar o e-mail de redefinição de senha; o link gerado foi invalidado.',
        'resultado'   => 'erro',
        ]);
        // A falha de envio gera um único evento de erro, gravado junto com a invalidação do token.
        $this->seeNumRecords(1, 'eventos_auditoria', ['resultado' => 'erro']);
        $this->dontSeeInDatabase('auth_identities', [
        'user_id' => $alvo->id,
        'type'    => \App\Models\IdentidadeRecuperacaoModel::TIPO_TOKEN,
        ]);
    }

    public function testLinkEmitidoPeloOperadorTemValidadeConfigurada(): void
    {
        $admin = $this->criarOperadorComSenha('admin.link.validade', 'SenhaCorreta@123');
        $alvo  = $this->criarUsuarioAlvo('alvo.link.validade', 'alvo.link.validade@example.test', 1);

        $antes = Time::now()->getTimestamp();
        $this->solicitarComoOperador($admin, $alvo)->assertStatus(200);
        $depois = Time::now()->getTimestamp();

        $token     = $this->tokenEmitidoPara($alvo);
        $validade  = (int) setting('Auth.magicLinkLifetime');
        $expiracao = Time::parse((string) $token['expires'])->getTimestamp();

        $this->assertGreaterThanOrEqual($antes + $validade, $expiracao);
        $this->assertLessThanOrEqual($depois + $validade, $expiracao);
        $this->assertSame((string) $alvo->versao_sessao, (string) $token['extra']);
    }

    public function testLinkEmitidoPeloOperadorExpiradoERecusado(): void
    {
        $admin = $this->criarOperadorComSenha('admin.link.expirado', 'SenhaCorreta@123');
        $alvo  = $this->criarUsuarioAlvo('alvo.link.expirado', 'alvo.link.expirado@example.test', 1);

        $this->solicitarComoOperador($admin, $alvo)->assertStatus(200);
        $token = $this->tokenEmitidoPara($alvo);

        $this->db->table('auth_identities')
        ->where('id', $token['id'])
        ->update(['expires' => Time::now()->subSeconds(5)->toDateTimeString()]);
        auth()->logout();

        $resposta = $this->withSession($_SESSION)
        ->get('recuperar-senha/verificar?token=' . $token['secret']);

        $resposta->assertRedirectTo('/recuperar-senha');
        $resposta->assertSessionHas('error');
        $this->assertNull(session()->getTempdata('autorizacaoRedefinicaoSenha'));
    }

    public function testDestinatarioConcluiRedefinicaoComLinkEmitidoPeloOperador(): void
    {
        $admin = $this->criarOperadorComSenha('admin.ciclo', 'SenhaCorreta@123');
        $alvo  = $this->criarUsuarioAlvo('alvo.ciclo', 'alvo.ciclo@example.test', 1);

        $this->solicitarComoOperador($admin, $alvo)->assertStatus(200);
        $segredo = (string) $this->tokenEmitidoPara($alvo)['secret'];
        auth()->logout(); // a partir daqui quem age é o destinatário

        $this->withSession($_SESSION)
        ->get('recuperar-senha/verificar?token=' . $segredo)
        ->assertRedirectTo('/reset-password');
        $this->dontSeeInDatabase('auth_identities', [
        'type'   => IdentidadeRecuperacaoModel::TIPO_TOKEN,
        'secret' => $segredo,
        ]);

        $senhaNova = 'Qz7!vK2m#Rt9wXp';
        $resposta  = $this->withSession($_SESSION)->post('reset-password', [
        'senha-nova'           => $senhaNova,
        'confirmar-senha-nova' => $senhaNova,
        csrf_token()           => csrf_hash(),
        ]);

        $resposta->assertRedirectTo('/login');

        $identidade = $this->db->table('auth_identities')
        ->where('user_id', $alvo->id)
        ->where('type', 'email_password')
        ->get()
        ->getRowArray();

        $this->assertNotNull($identidade);

        $hash = (string) $identidade['secret2'];

        $this->assertTrue(password_verify($senhaNova, $hash));
        $this->assertFalse(password_verify('SenhaAlvo@123', $hash));

        // O mesmo link não vale uma segunda vez.
        $this->withSession($_SESSION)
        ->get('recuperar-senha/verificar?token=' . $segredo)
        ->assertRedirectTo('/recuperar-senha');

        // As duas pontas ficam auditadas: o operador pediu, o destinatário concluiu.
        $this->seeInDatabase('eventos_auditoria', [
        'acao'        => 'solicitar_redefinicao_senha_admin',
        'usuario_id'  => $admin->id,
        'entidade_id' => (string) $alvo->id,
        'resultado'   => 'concluida',
        ]);
        $this->seeInDatabase('eventos_auditoria', [
        'acao'        => 'redefinir_senha',
        'usuario_id'  => null,
        'entidade_id' => (string) $alvo->id,
        'resultado'   => 'concluida',
        ]);
    }

    public function testFalhaNaGeracaoDoTokenRetornaErroEAudita(): void
    {
        $admin = $this->criarOperadorComSenha('admin.falha.token', 'SenhaCorreta@123');
        $alvo  = $this->criarUsuarioAlvo('alvo.falha.token', 'falha.token@example.test', 1);

        $identidadeEmailSenha = model(IdentidadeRecuperacaoModel::class)
            ->getIdentityByType($alvo, \CodeIgniter\Shield\Authentication\Authenticators\Session::ID_TYPE_EMAIL_PASSWORD);

        $modeloMock = $this->createMock(IdentidadeRecuperacaoModel::class);
        $modeloMock->method('getIdentityByType')->willReturn($identidadeEmailSenha);
        $modeloMock->method('insert')->willReturn(false);

        $servico = new RedefinirSenhaService($modeloMock);
        Services::injectMock('redefinirSenhaService', $servico);

        $resposta = $this->actingAs($admin)
            ->withSession()
            ->post($this->endpointParaUsuario((int) $alvo->id), [
                csrf_token()  => csrf_hash(),
                'senha_admin' => 'SenhaCorreta@123',
            ]);

        $resposta->assertStatus(500);
        $json = json_decode((string) $resposta->getJSON(), true);

        $this->assertIsArray($json);
        $this->assertFalse($json['sucesso'] ?? true);
        $this->assertSame('FALHA_GERACAO_SOLICITACAO', $json['codigo'] ?? null);
        $this->assertNotEmpty($json['csrf']['hash'] ?? null);

        $this->dontSeeInDatabase('auth_identities', [
            'user_id' => $alvo->id,
            'type'    => IdentidadeRecuperacaoModel::TIPO_TOKEN,
        ]);

        $this->seeInDatabase('eventos_auditoria', [
            'acao'        => 'solicitar_redefinicao_senha_admin',
            'usuario_id'  => $admin->id,
            'entidade_id' => (string) $alvo->id,
            'resultado'   => 'erro',
        ]);
    }

    public function testFalhaNaAuditoriaNaoDeixaTokenValidoNemEnviaEmail(): void
    {
        $admin = $this->criarOperadorComSenha('admin.falha.auditoria', 'SenhaCorreta@123');
        $alvo  = $this->criarUsuarioAlvo('alvo.falha.auditoria', 'falha.auditoria@example.test', 1);

        $email = $this->createMock(Email::class);
        foreach (['setMailType', 'setFrom', 'setTo', 'setSubject', 'setMessage', 'clear'] as $metodo) {
            $email->method($metodo)->willReturnSelf();
        }
        $email->expects($this->never())->method('send');
        Services::injectMock('email', $email);

        $tabela = $this->db->escapeIdentifiers($this->db->prefixTable('eventos_auditoria'));
        $this->db->query(
            'CREATE TRIGGER falha_auditoria_token BEFORE INSERT ON ' . $tabela
            . " WHEN NEW.resultado = 'concluida' BEGIN SELECT RAISE(ABORT, 'falha de auditoria'); END",
        );

        $resposta = $this->actingAs($admin)
            ->withSession()
            ->post($this->endpointParaUsuario((int) $alvo->id), [
                csrf_token()  => csrf_hash(),
                'senha_admin' => 'SenhaCorreta@123',
            ]);

        $resposta->assertStatus(500);
        $corpo = json_decode((string) $resposta->getJSON(), true);
        $this->assertSame('FALHA_GERACAO_SOLICITACAO', $corpo['codigo'] ?? null);
        $this->dontSeeInDatabase('auth_identities', [
            'user_id' => $alvo->id,
            'type'    => IdentidadeRecuperacaoModel::TIPO_TOKEN,
        ]);
        $this->seeInDatabase('eventos_auditoria', [
            'acao'        => 'solicitar_redefinicao_senha_admin',
            'entidade_id' => (string) $alvo->id,
            'resultado'   => 'erro',
        ]);
        $this->dontSeeInDatabase('eventos_auditoria', ['resultado' => 'concluida']);
    }
}
