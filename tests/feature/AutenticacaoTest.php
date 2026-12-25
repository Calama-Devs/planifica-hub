<?php

namespace Tests\Feature;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Security\Exceptions\SecurityException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use CodeIgniter\I18n\Time;
use CodeIgniter\Shield\Commands\User as ComandoUsuario;
use CodeIgniter\Shield\Commands\Utils\InputOutput;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Models\UserIdentityModel;
use CodeIgniter\Shield\Models\UserModel;
use CodeIgniter\Shield\Models\RememberModel;
use CodeIgniter\Email\Email;
use Config\Services;

final class AutenticacaoTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace = null;

    private string $senha;

    protected function setUp(): void
    {
        $this->resetServices();
        parent::setUp();

        $this->senha = 'Inicial@9' . bin2hex(random_bytes(24));
    }

    protected function tearDown(): void
    {
        service('settings')->forget('Auth.validFields');
        // A migration da auditoria bloqueia o rollback com eventos gravados, como a troca de senha pelo perfil.
        $this->db->table('eventos_auditoria')->emptyTable();

        parent::tearDown();
    }

    public function testExibeLoginComTokenCsrf(): void
    {
        $resposta = $this->get('login');

        $resposta->assertOK();
        $resposta->assertSeeElement('input[name=' . csrf_token() . ']');
        $resposta->assertSeeElement('input[name=password]');
    }

    public function testExibeTelaDeLoginComIdentidadeVisualELabels(): void
    {
        $resposta = $this->get('login');

        $resposta->assertOK();
        $resposta->assertSee('PlanIFica');
        $resposta->assertSee('Calama Devs');
        $resposta->assertSee('Entrar');
        $camposValidos = setting('Auth.validFields') ?? ['email'];
        if (count($camposValidos) > 1) {
            $campoIdentificador = 'login';
        } elseif ($camposValidos === ['username']) {
            $campoIdentificador = 'username';
        } else {
            $campoIdentificador = 'email';
        }

        $resposta->assertSeeElement('label[for=' . $campoIdentificador . ']');
        $resposta->assertSeeElement('input[name=' . $campoIdentificador . ']');
        $resposta->assertSeeElement('label[for=password]');
        $resposta->assertSeeElement('input[name=password]');
        $resposta->assertSeeElement('input[name=' . csrf_token() . ']');
        $resposta->assertSeeElement('button[type=submit]');
        $resposta->assertSee('Esqueceu a senha?');
        $resposta->assertSee('assets/vendor/mdi/css/materialdesignicons.min.css');
        $resposta->assertSee('assets/css/modern-vertical/style.css');
        $resposta->assertSee('assets/css/custom.css');
    }

    public function testRenderizaCampoUsuarioQuandoConfiguradoApenasParaUsername(): void
    {
        service('settings')->set('Auth.validFields', ['username']);

        $resposta = $this->get('login');

        $resposta->assertOK();
        $resposta->assertSeeElement('label[for=username]');
        $resposta->assertSeeElement('input[name=username]');
    }

    public function testRenderizaCampoLoginQuandoConfiguradoParaMultiplosValidFields(): void
    {
        service('settings')->set('Auth.validFields', ['email', 'username']);

        $resposta = $this->get('login');

        $resposta->assertOK();
        $resposta->assertSeeElement('label[for=login]');
        $resposta->assertSeeElement('input[name=login]');
        $resposta->assertSee('E-mail ou Usuário');
    }

    public function testRecusaExibicaoDePaginaDeCadastro(): void
    {
        $resposta = $this->get('register');

        $resposta->assertRedirect();
    }

    public function testRecusaLoginSemTokenCsrf(): void
    {
        $this->expectException(SecurityException::class);

        $this->post('login', ['email' => 'teste@example.com', 'password' => $this->senha]);
    }

    public function testRecusaCadastroPublico(): void
    {
        $resposta = $this->enviarFormulario('register', [
            'email' => 'teste@example.com',
            'username' => 'usuario.teste',
            'password' => $this->senha,
            'password_confirm' => $this->senha,
        ]);

        $resposta->assertRedirect();
        $resposta->assertSessionHas('error');
        $this->dontSeeInDatabase('users', ['username' => 'usuario.teste']);
    }

    public function testAutenticaUsuarioCadastrado(): void
    {
        $this->criarUsuario();
        auth()->logout();

        $resposta = $this->enviarFormulario('login', [
            'email' => 'teste@example.com',
            'password' => $this->senha,
        ]);

        $resposta->assertRedirectTo(rtrim(site_url('/'), '/'));
        $this->assertTrue(auth()->loggedIn());
    }

    public function testRecusaLoginDeContaDesativada(): void
    {
        $usuario = $this->criarUsuario();
        $usuario->deactivate();
        auth()->logout();

        $resposta = $this->enviarFormulario('login', [
            'email'    => 'teste@example.com',
            'password' => $this->senha,
        ]);

        $resposta->assertRedirectTo('/login');
        $resposta->assertSessionHas('error');
        $this->assertFalse(auth()->loggedIn());
    }

    public function testEncerraSessaoQuandoContaEDesativada(): void
    {
        $usuario = $this->criarUsuario();
        auth()->login($usuario);

        $usuario->deactivate();

        $resposta = $this->withSession($_SESSION)->get('/');

        $resposta->assertRedirectTo('/login');
        $resposta->assertSessionHas('error');
        $this->assertFalse(auth()->loggedIn());
    }

    public function testRememberMeNaoAutenticaContaDesativada(): void
    {
        $usuario   = $this->criarUsuario();
        $selector  = bin2hex(random_bytes(12));
        $validator = bin2hex(random_bytes(20));

        model(RememberModel::class)->insert([
            'user_id'         => $usuario->id,
            'selector'        => $selector,
            'hashedValidator' => hash('sha256', $validator),
            'expires'         => Time::now()->addDays(1),
        ]);

        $usuario->deactivate();
        $nomeCookie = setting('Cookie.prefix') . setting('Auth.sessionConfig')['rememberCookieName'];
        service('superglobals')->setCookie($nomeCookie, $selector . ':' . $validator);

        $resposta = $this->get('/');

        $resposta->assertRedirectTo('/login');
        $resposta->assertSessionHas('error');
        $this->assertFalse(auth()->loggedIn());
        $this->dontSeeInDatabase('auth_remember_tokens', ['selector' => $selector]);
    }

    public function testMagicLinkNaoAutenticaContaDesativada(): void
    {
        $usuario = $this->criarUsuario();
        $token = bin2hex(random_bytes(32));

        model(UserIdentityModel::class)->insert([
            'user_id' => $usuario->id,
            'type'    => 'magic-link',
            'secret'  => $token,
            'expires' => Time::now()->addHours(1),
        ]);
        $usuario->deactivate();
        auth()->logout();

        $resposta = $this->get('login/verify-magic-link?token=' . rawurlencode($token));

        $resposta->assertRedirectTo('/login/magic-link');
        $resposta->assertSessionHas('error');
        $this->assertFalse(auth()->loggedIn());
        $this->assertNull(
            model(UserIdentityModel::class)->getIdentityBySecret('magic-link', $token)
        );
        $this->seeInDatabase('eventos_auditoria', [
            'modulo'        => 'autenticacao',
            'acao'          => 'invalidar_link_acesso',
            'entidade_tipo' => 'conta',
            'entidade_id'   => (string) $usuario->id,
            'resultado'     => 'concluida',
        ]);
    }

    public function testPrimeiroAdministradorCriadoPelaCliPrecisaDeAtivacaoParaAcessarCatalogo(): void
    {
        $credenciais = ['email' => 'primeiro.admin@example.com', 'password' => $this->senha];
        $terminal = $this->createMock(InputOutput::class);
        $terminal->method('prompt')->willReturnOnConsecutiveCalls($this->senha, $this->senha, 'y');
        ComandoUsuario::setInputOutput($terminal);

        try {
            $comandos = service('commands');
            $this->assertSame(EXIT_SUCCESS, $comandos->run('shield:user', [
                'create', 'n' => 'primeiro.admin', 'e' => $credenciais['email'], 'g' => 'superadmin',
            ]));
            $this->enviarFormulario('login', $credenciais)->assertRedirectTo('/login');
            $this->assertFalse(auth()->loggedIn());

            $this->assertSame(EXIT_SUCCESS, $comandos->run('shield:user', ['activate', 'e' => $credenciais['email']]));
            $this->enviarFormulario('login', $credenciais)->assertRedirectTo(rtrim(site_url('/'), '/'));
            $this->withSession($_SESSION)->get('admin/permissoes')->assertSee('Grupos e permissões');
        } finally {
            ComandoUsuario::resetInputOutput();
        }
    }

    public function testRecusaSenhaIncorreta(): void
    {
        $this->criarUsuario();
        auth()->logout();

        $resposta = $this->enviarFormulario('login', [
            'email' => 'teste@example.com',
            'password' => bin2hex(random_bytes(24)),
        ]);

        $resposta->assertRedirectTo('/login');
        $resposta->assertSessionHas('error');
        $this->assertFalse(auth()->loggedIn());
    }

    public function testEncerraSessaoComTokenCsrf(): void
    {
        $usuario = $this->criarUsuario();
        auth()->login($usuario);

        $resposta = $this->enviarFormulario('logout', []);

        $resposta->assertRedirectTo('/login');
        $this->assertFalse(auth()->loggedIn());
    }

    public function testRecusaLogoutSemTokenCsrf(): void
    {
        $usuario = $this->criarUsuario();
        auth()->login($usuario);
        $this->expectException(SecurityException::class);

        $this->withSession($_SESSION)->post('logout');
    }

    public function testNaoPermiteLogoutPorGet(): void
    {
        $usuario = $this->criarUsuario();
        auth()->login($usuario);
        $this->expectException(PageNotFoundException::class);

        $this->withSession($_SESSION)->get('logout');
    }

    private function criarUsuario(string $email = 'teste@example.com', string $nomeUsuario = 'usuario.teste'): User
    {
        $usuarios = model(UserModel::class);
        $usuario  = new User(['username' => $nomeUsuario, 'active' => true]);
        $usuarios->save($usuario);

        /** @var User $usuario */
        $usuario = $usuarios->findById($usuarios->getInsertID());
        $usuario->createEmailIdentity([
            'email'    => $email,
            'password' => $this->senha,
        ]);

        return $usuario;
    }

    private function cadastrarUsuario(): User
    {
        $usuario = $this->criarUsuario();
        auth()->login($usuario);

        return $usuario;
    }

    private function enviarFormulario(string $rota, array $campos): TestResponse
    {
        $campos[csrf_token()] = csrf_hash();

        return $this->withSession($_SESSION)->post($rota, $campos);
    }

    private function executarRedefinicao(string $senhaNova, string $confirmacao): TestResponse
    {
        return $this->enviarFormulario('reset-password', [
            'senha-nova' => $senhaNova,
            'confirmar-senha-nova' => $confirmacao,
        ]);
    }

    private function executarAlteracaoPeloPerfil(
        string $senhaAtual,
        string $senhaNova,
        string $confirmacao,
        ?string $csrf = null
    ): TestResponse {
        $campos = [
            'senha-atual' => $senhaAtual,
            'senha-nova' => $senhaNova,
            'confirmar-senha-nova' => $confirmacao,
        ];

        $campos[csrf_token()] = $csrf ?? csrf_hash();

        return $this->withSession($_SESSION)->post('perfil/alterar-senha', $campos);
    }

    private function buscarHashDaSenha(string $email = 'teste@example.com'): string
    {
        $identidade = $this->db
            ->table('auth_identities')
            ->select('secret2')
            ->where('secret', $email)
            ->get()
            ->getRowArray();

        $this->assertNotNull($identidade);

        return $identidade['secret2'];
    }

    private function ativarUsuarioAutenticado(): void
    {
        $usuario = auth()->user();

        $this->assertNotNull($usuario);

        $usuario->active = 1;
        $this->db
            ->table('users')
            ->where('id', $usuario->id)
            ->update(['active' => 1]);
    }

    private function iniciarRedefinicaoTemporaria(): void
    {
        $usuario = auth()->user();

        $this->assertNotNull($usuario);

        auth()->logout();
        $this->autorizarRedefinicao($usuario);
    }

    private function autorizarRedefinicao(User $usuario): void
    {
        session()->setTempdata(
            'autorizacaoRedefinicaoSenha',
            ['usuario_id' => (int) $usuario->id, 'versao_sessao' => (int) $usuario->versao_sessao],
            setting('Auth.magicLinkLifetime')
        );
    }

    public function testExibeSolicitacaoDeRedefinicaoComTokenCsrf(): void
    {
        $resposta = $this->get('recuperar-senha');

        $resposta->assertOK();
        $resposta->assertSeeElement('input[name=' . csrf_token() . ']');
        $resposta->assertSeeElement('input[name=email]');
        $resposta->assertSeeElement('form[data-envio-unico=true]');
        $resposta->assertSeeElement('button[data-texto-processando=Enviando...]');
        $resposta->assertSeeElement('script[data-script-envio-unico=true]');
    }

    public function testRenderizaEmailDeRedefinicaoComTodosOsDadosNecessarios(): void
    {
        $mensagem = view('redefinirsenha/mensagem_email', [
            'token'          => 'token-de-teste',
            'user'           => new User(['username' => 'usuario.teste']),
            'date'           => Time::now()->toDateTimeString(),
            'urlVerificacao' => site_url('recuperar-senha/verificar'),
        ], ['debug' => false]);

        $this->assertStringContainsString('token-de-teste', $mensagem);
        $this->assertStringContainsString('recuperar-senha&#x2F;verificar', $mensagem);
    }

    public function testRecusaSolicitacaoDeRedefinicaoSemTokenCsrf(): void
    {
        $this->expectException(SecurityException::class);

        $this->post('recuperar-senha', ['email' => 'teste@example.com']);
    }

    public function testRedirecionaConfirmacaoAposSolicitarRedefinicao(): void
    {
        $resposta = $this->enviarFormulario('recuperar-senha', ['email' => 'teste@example.com']);

        $resposta->assertRedirectTo('/recuperar-senha/enviado');

        $confirmacao = $this->withSession($_SESSION)->get('recuperar-senha/enviado');

        $confirmacao->assertOK();
        $confirmacao->assertSee('Verifique seu e-mail');
    }

    public function testLimitaSolicitacoesDeRedefinicaoPorIp(): void
    {
        service('throttler')->remove(md5(service('request')->getIPAddress()));

        for ($tentativa = 1; $tentativa <= 10; $tentativa++) {
            $resposta = $this->enviarFormulario('recuperar-senha', [
                'email' => 'inexistente' . $tentativa . '@example.com',
            ]);

            $resposta->assertRedirectTo('/recuperar-senha/enviado');
        }

        $resposta = $this->enviarFormulario('recuperar-senha', [
            'email' => 'inexistente11@example.com',
        ]);

        $resposta->assertStatus(429);
    }

    public function testMantemRedirecionamentoNativoDoMagicLink(): void
    {
        $redirecionamento = config(\Config\Auth::class)->loginRedirect();

        $this->assertSame(rtrim(site_url('/'), '/'), rtrim($redirecionamento, '/'));
    }

    public function testLimitaVerificacoesDeMagicLinkPorIp(): void
    {
        service('throttler')->remove(md5(service('request')->getIPAddress()));

        for ($tentativa = 1; $tentativa <= 10; $tentativa++) {
            $resposta = $this->get('login/verify-magic-link?token=token-invalido-' . $tentativa);

            $resposta->assertRedirectTo('/login/magic-link');
        }

        $resposta = $this->get('login/verify-magic-link?token=token-invalido-11');

        $resposta->assertStatus(429);
    }

    public function testValidaEConsomeTokenDeRedefinicaoSemAfetarMagicLink(): void
    {
        $usuario = $this->criarUsuario();
        $token   = bin2hex(random_bytes(20));

        $this->db->table('users')->where('id', $usuario->id)->update(['active' => 1]);

        model(UserIdentityModel::class)->insert([
            'user_id' => $usuario->id,
            'type'    => 'magic-link-reset',
            'secret'  => $token,
            'extra'   => (string) $usuario->versao_sessao,
            'expires' => Time::now()->addHours(1),
        ]);
        model(UserIdentityModel::class)->insert([
            'user_id' => $usuario->id,
            'type'    => 'magic-link',
            'secret'  => 'token-login-nativo',
            'expires' => Time::now()->addHours(1),
        ]);
        auth()->logout();

        $resposta = $this->get('recuperar-senha/verificar?token=' . $token);

        $resposta->assertRedirectTo('/reset-password');
        $this->assertFalse(auth()->loggedIn());
        $this->assertSame(
            ['usuario_id' => (int) $usuario->id, 'versao_sessao' => (int) $usuario->versao_sessao],
            session()->getTempdata('autorizacaoRedefinicaoSenha')
        );
        $this->dontSeeInDatabase('auth_identities', ['type' => 'magic-link-reset', 'secret' => $token]);
        $this->seeInDatabase('auth_identities', ['type' => 'magic-link', 'secret' => 'token-login-nativo']);
        $this->seeInDatabase('eventos_auditoria', [
            'usuario_id'    => null,
            'modulo'        => 'autenticacao',
            'acao'          => 'usar_link_redefinicao_senha',
            'entidade_tipo' => 'conta',
            'entidade_id'   => (string) $usuario->id,
            'resultado'     => 'concluida',
        ]);
    }

    public function testSolicitacaoDeRecuperacaoGravaTokenEAuditoriaJuntos(): void
    {
        $usuario = $this->criarUsuario();
        $this->db->table('users')->where('id', $usuario->id)->update(['active' => 1]);
        $this->simularEnvioDeEmail(true);

        $this->enviarFormulario('recuperar-senha', ['email' => 'teste@example.com'])
            ->assertRedirectTo('/recuperar-senha/enviado');

        $this->seeInDatabase('auth_identities', ['user_id' => $usuario->id, 'type' => 'magic-link-reset']);
        $this->seeInDatabase('eventos_auditoria', [
            'usuario_id'    => null,
            'modulo'        => 'autenticacao',
            'acao'          => 'solicitar_redefinicao_senha',
            'entidade_tipo' => 'conta',
            'entidade_id'   => (string) $usuario->id,
            'resultado'     => 'concluida',
        ]);
    }

    public function testEmailDeRecuperacaoSaiDepoisDoCommitDoTokenEDaAuditoria(): void
    {
        $usuario = $this->criarUsuario();
        $this->db->table('users')->where('id', $usuario->id)->update(['active' => 1]);
        $estadoNoEnvio = [];
        $this->simularEnvioDeEmail(true, function () use (&$estadoNoEnvio, $usuario): bool {
            $estadoNoEnvio = [
                'transacao' => db_connect()->transDepth,
                'tokens'    => $this->db->table('auth_identities')
                    ->where(['user_id' => $usuario->id, 'type' => 'magic-link-reset'])
                    ->countAllResults(),
                'eventos'   => $this->db->table('eventos_auditoria')->countAllResults(),
            ];

            return true;
        });

        $this->enviarFormulario('recuperar-senha', ['email' => 'teste@example.com']);

        // O SMTP não segura a transação: no envio, token e evento já estão confirmados.
        $this->assertSame(['transacao' => 0, 'tokens' => 1, 'eventos' => 1], $estadoNoEnvio);
    }

    public function testFalhaNoEnvioDaRecuperacaoInvalidaTokenEAuditaErro(): void
    {
        $usuario = $this->criarUsuario();
        $this->db->table('users')->where('id', $usuario->id)->update(['active' => 1]);
        $this->simularEnvioDeEmail(false);

        $this->enviarFormulario('recuperar-senha', ['email' => 'teste@example.com'])
            ->assertRedirectTo('/recuperar-senha/enviado');

        $this->dontSeeInDatabase('auth_identities', ['user_id' => $usuario->id, 'type' => 'magic-link-reset']);
        $this->seeNumRecords(1, 'eventos_auditoria', ['resultado' => 'concluida']);
        $this->seeInDatabase('eventos_auditoria', [
            'usuario_id'    => null,
            'modulo'        => 'autenticacao',
            'acao'          => 'solicitar_redefinicao_senha',
            'entidade_tipo' => 'conta',
            'entidade_id'   => (string) $usuario->id,
            'descricao'     => 'Falha ao enviar o e-mail de redefinição de senha; o link gerado foi invalidado.',
            'resultado'     => 'erro',
        ]);
    }

    private function simularEnvioDeEmail(bool $enviado, ?callable $aoEnviar = null): void
    {
        $email = $this->createMock(Email::class);

        foreach (['setMailType', 'setFrom', 'setTo', 'setSubject', 'setMessage', 'clear'] as $metodo) {
            $email->method($metodo)->willReturnSelf();
        }

        if ($aoEnviar !== null) {
            $email->method('send')->willReturnCallback($aoEnviar);
        } else {
            $email->method('send')->willReturn($enviado);
        }

        Services::injectMock('email', $email);
    }

    public function testRecusaTokenInvalidoExpiradoOuReutilizado(): void
    {
        $usuario = $this->criarUsuario();
        $this->db->table('users')->where('id', $usuario->id)->update(['active' => 1]);
        $modeloIdentidade = model(UserIdentityModel::class);

        $invalido = service('redefinirSenhaService')->validarTokenRedefinicao('token-invalido');
        $this->assertFalse($invalido['sucesso']);

        $modeloIdentidade->insert([
            'user_id' => $usuario->id,
            'type'    => 'magic-link-reset',
            'secret'  => 'token-expirado',
            'expires' => Time::now()->subHours(1),
        ]);
        $expirado = service('redefinirSenhaService')->validarTokenRedefinicao('token-expirado');
        $this->assertFalse($expirado['sucesso']);
        $this->dontSeeInDatabase('auth_identities', ['secret' => 'token-expirado']);

        $modeloIdentidade->insert([
            'user_id' => $usuario->id,
            'type'    => 'magic-link-reset',
            'secret'  => 'token-unico',
            'extra'   => (string) $usuario->versao_sessao,
            'expires' => Time::now()->addHours(1),
        ]);
        $primeiroUso = service('redefinirSenhaService')->validarTokenRedefinicao('token-unico');
        $segundoUso  = service('redefinirSenhaService')->validarTokenRedefinicao('token-unico');

        $this->assertTrue($primeiroUso['sucesso']);
        $this->assertFalse($segundoUso['sucesso']);
    }

    public function testBloqueiaRedefinicaoSemAutenticacaoPorMagicLink(): void
    {
        $this->cadastrarUsuario();
        $hashAnterior = $this->buscarHashDaSenha();

        $resposta = $this->enviarFormulario('reset-password', [
            'senha-nova' => 'NovaSenha@123',
            'confirmar-senha-nova' => 'NovaSenha@123',
            'usuario_id' => '999999',
        ]);

        $resposta->assertRedirectTo('/recuperar-senha');
        $this->assertSame($hashAnterior, $this->buscarHashDaSenha());
    }

    public function testRecusaNovaSenhaInvalida(): void
    {
        $this->cadastrarUsuario();
        $this->ativarUsuarioAutenticado();
        $this->iniciarRedefinicaoTemporaria();
        $hashAnterior = $this->buscarHashDaSenha();

        $resposta = $this->executarRedefinicao('curta', 'curta');

        $resposta->assertRedirect();
        $resposta->assertSessionHas('error');
        $resposta->assertSessionMissing('_ci_old_input');
        $this->assertSame($hashAnterior, $this->buscarHashDaSenha());
    }

    public function testRecusaSenhaComInformacaoPessoalPeloShield(): void
    {
        $this->cadastrarUsuario();
        $this->ativarUsuarioAutenticado();
        $this->iniciarRedefinicaoTemporaria();
        $hashAnterior = $this->buscarHashDaSenha();
        $senhaPessoal = 'Usuario.teste@123';

        $resposta = $this->executarRedefinicao($senhaPessoal, $senhaPessoal);

        $resposta->assertRedirect();
        $resposta->assertSessionHas(
            'error',
            'A senha não pode conter informações do nome de usuário ou do e-mail.'
        );
        $this->assertSame($hashAnterior, $this->buscarHashDaSenha());
    }

    public function testRecusaSenhaComumPeloShield(): void
    {
        $this->cadastrarUsuario();
        $this->ativarUsuarioAutenticado();
        $this->iniciarRedefinicaoTemporaria();
        $hashAnterior = $this->buscarHashDaSenha();

        $resposta = $this->executarRedefinicao('password', 'password');

        $resposta->assertRedirect();
        $resposta->assertSessionHas('error', 'A senha informada é muito comum. Escolha outra senha.');
        $this->assertSame($hashAnterior, $this->buscarHashDaSenha());
    }

    public function testAceitaSenhaSemMaiusculaQuandoAprovadaPeloShield(): void
    {
        $this->cadastrarUsuario();
        $this->ativarUsuarioAutenticado();
        $this->iniciarRedefinicaoTemporaria();

        $resposta = $this->executarRedefinicao('nova-senha@123', 'nova-senha@123');

        $resposta->assertRedirectTo('/login');
        $resposta->assertSessionHas('success');
        $this->assertTrue(password_verify('nova-senha@123', $this->buscarHashDaSenha()));
    }

    public function testRecusaSenhaAnteriorNaRedefinicao(): void
    {
        $this->cadastrarUsuario();
        $this->ativarUsuarioAutenticado();
        $this->iniciarRedefinicaoTemporaria();
        $hashAnterior = $this->buscarHashDaSenha();

        $resposta = $this->executarRedefinicao($this->senha, $this->senha);

        $resposta->assertRedirect();
        $resposta->assertSessionHas('error', 'A nova senha deve ser diferente da senha atual.');
        $this->assertSame($hashAnterior, $this->buscarHashDaSenha());
    }

    public function testRecusaConfirmacaoDeSenhaDivergente(): void
    {
        $this->cadastrarUsuario();
        $this->ativarUsuarioAutenticado();
        $this->iniciarRedefinicaoTemporaria();
        $hashAnterior = $this->buscarHashDaSenha();

        $resposta = $this->executarRedefinicao('NovaSenha@123', 'OutraSenha@123');

        $resposta->assertRedirect();
        $resposta->assertSessionHas('error');
        $resposta->assertSessionMissing('_ci_old_input');
        $this->assertSame($hashAnterior, $this->buscarHashDaSenha());
    }

    public function testRecusaRedefinicaoSemTokenCsrf(): void
    {
        $this->cadastrarUsuario();
        $this->ativarUsuarioAutenticado();
        $this->iniciarRedefinicaoTemporaria();
        $this->expectException(SecurityException::class);

        $this->withSession($_SESSION)->post('reset-password', [
            'senha-nova' => 'NovaSenha@123',
            'confirmar-senha-nova' => 'NovaSenha@123',
        ]);
    }

    public function testPermiteSolicitarRecuperacaoComSessaoAutenticada(): void
    {
        $this->cadastrarUsuario();

        $resposta = $this->withSession($_SESSION)->get('recuperar-senha');

        $resposta->assertOK();
        $this->assertTrue(auth()->loggedIn());
    }

    public function testRecusaTokenInvalidoSemEncerrarSessaoAutenticada(): void
    {
        $this->cadastrarUsuario();

        $resposta = $this->withSession($_SESSION)->get('recuperar-senha/verificar?token=invalido');

        $resposta->assertRedirectTo('/recuperar-senha');
        $resposta->assertSessionHas('error');
        $this->assertTrue(auth()->loggedIn());
    }

    public function testAutorizacaoTemporariaNaoLiberaRotaProtegida(): void
    {
        $usuario = $this->criarUsuario();
        $this->autorizarRedefinicao($usuario);

        $resposta = $this->withSession($_SESSION)->get('/');

        $resposta->assertRedirectTo(site_url('login'));
        $this->assertFalse(auth()->loggedIn());
    }

    public function testPermiteRedefinicaoComAutorizacaoTemporariaSemAutenticacao(): void
    {
        $this->cadastrarUsuario();
        $this->iniciarRedefinicaoTemporaria();

        $resposta = $this->withSession($_SESSION)->get('reset-password');

        $resposta->assertOK();
        $this->assertFalse(auth()->loggedIn());
    }

    public function testExibeAlteracaoPeloPerfilComSenhaAtual(): void
    {
        $this->cadastrarUsuario();

        $resposta = $this->withSession($_SESSION)->get('perfil');

        $resposta->assertOK();
        $resposta->assertSeeElement('input[name=senha-atual]');
        $resposta->assertSeeElement('input[name=senha-nova]');
        $resposta->assertSeeElement('input[name=confirmar-senha-nova]');
        $resposta->assertSeeElement('input[name=' . csrf_token() . ']');
    }

    public function testRecusaAlteracaoPeloPerfilSemAutenticacao(): void
    {
        $resposta = $this->executarAlteracaoPeloPerfil('Atual@123', 'NovaSenha@123', 'NovaSenha@123');

        $resposta->assertRedirectTo('/login');
    }

    public function testRecusaSenhaAtualIncorretaEMantemCampoNaTela(): void
    {
        $this->cadastrarUsuario();
        $this->ativarUsuarioAutenticado();
        $hashAnterior = $this->buscarHashDaSenha();

        $resposta = $this->executarAlteracaoPeloPerfil(
            'SenhaAtualIncorreta@123',
            'NovaSenha@123',
            'NovaSenha@123'
        );

        $resposta->assertStatus(422);
        $resposta->assertJSONFragment(['codigo' => 'SENHA_ATUAL_INCORRETA', 'sucesso' => false]);
        $this->assertSame($hashAnterior, $this->buscarHashDaSenha());
        $this->assertTrue(auth()->loggedIn());

        $tela = $this->withSession($_SESSION)->get('perfil');

        $tela->assertOK();
        $tela->assertSeeElement('input[name=senha-atual]');
    }

    public function testRecusaNovaSenhaIgualASenhaAtual(): void
    {
        $this->cadastrarUsuario();
        $this->ativarUsuarioAutenticado();
        $hashAnterior = $this->buscarHashDaSenha();

        $resposta = $this->executarAlteracaoPeloPerfil($this->senha, $this->senha, $this->senha);

        $resposta->assertStatus(422);
        $resposta->assertJSONFragment(['codigo' => 'NOVA_SENHA_IGUAL_ATUAL', 'sucesso' => false]);
        $this->assertSame($hashAnterior, $this->buscarHashDaSenha());
        $this->assertTrue(auth()->loggedIn());
    }

    public function testAlteraSenhaPeloPerfilEExigeNovaSenhaNoProximoLogin(): void
    {
        $this->cadastrarUsuario();
        $this->ativarUsuarioAutenticado();
        $senhaAnterior = $this->senha;
        $senhaNova = 'NovaSenha@123';

        $resposta = $this->executarAlteracaoPeloPerfil($senhaAnterior, $senhaNova, $senhaNova);

        $resposta->assertOK();
        $resposta->assertJSONFragment(['sucesso' => true, 'redirecionamento' => url_to('login')]);
        $this->assertArrayNotHasKey('csrf', json_decode($resposta->getJSON(), true));
        $resposta->assertSessionHas('success');
        $this->assertFalse(password_verify($senhaAnterior, $this->buscarHashDaSenha()));
        $this->assertTrue(password_verify($senhaNova, $this->buscarHashDaSenha()));
        $this->assertFalse(auth()->loggedIn());

        $loginComSenhaAnterior = $this->enviarFormulario('login', [
            'email' => 'teste@example.com',
            'password' => $senhaAnterior,
        ]);

        $loginComSenhaAnterior->assertRedirectTo('/login');
        $this->assertFalse(auth()->loggedIn());

        $loginComSenhaNova = $this->enviarFormulario('login', [
            'email' => 'teste@example.com',
            'password' => $senhaNova,
        ]);

        $loginComSenhaNova->assertRedirectTo(rtrim(site_url('/'), '/'));
        $this->assertTrue(auth()->loggedIn());
    }

    public function testRedefineSenhaERemoveAutorizacaoTemporaria(): void
    {
        $usuario = $this->cadastrarUsuario();
        $this->ativarUsuarioAutenticado();
        $this->iniciarRedefinicaoTemporaria();
        $senhaNova = 'NovaSenha@123';

        $resposta = $this->executarRedefinicao($senhaNova, $senhaNova);

        $resposta->assertRedirectTo('/login');
        $this->assertTrue(password_verify($senhaNova, $this->buscarHashDaSenha()));
        $this->assertFalse(auth()->loggedIn());
        $this->assertNull(session()->getTempdata('autorizacaoRedefinicaoSenha'));
        $resposta->assertSessionHas('success');
        $this->seeNumRecords(1, 'eventos_auditoria', []);
        $this->seeInDatabase('eventos_auditoria', [
            'usuario_id'    => null,
            'modulo'        => 'autenticacao',
            'acao'          => 'redefinir_senha',
            'entidade_tipo' => 'conta',
            'entidade_id'   => (string) $usuario->id,
            'resultado'     => 'concluida',
        ]);
    }

    public function testRemoveRotaGetDeAlteracaoPeloPerfil(): void
    {
        $this->cadastrarUsuario();
        $this->expectException(PageNotFoundException::class);

        $this->withSession($_SESSION)->get('perfil/alterar-senha');
    }

    public function testRecusaAlteracaoPeloPerfilSemCsrf(): void
    {
        $this->cadastrarUsuario();
        $this->expectException(SecurityException::class);

        $this->withSession($_SESSION)->post('perfil/alterar-senha', ['senha-atual' => $this->senha]);
    }

    public function testRedefinicaoPreservaSessaoDeOutraConta(): void
    {
        $usuarioAutenticado = $this->cadastrarUsuario();
        $this->ativarUsuarioAutenticado();
        $usuarioRedefinicao = $this->criarUsuario('alvo@example.com', 'usuario.alvo');
        $senhaAutenticada   = $this->buscarHashDaSenha();
        $senhaRedefinicao   = $this->buscarHashDaSenha('alvo@example.com');
        $token              = bin2hex(random_bytes(20));

        $this->db->table('users')->where('id', $usuarioRedefinicao->id)->update(['active' => 1]);
        model(UserIdentityModel::class)->insert([
            'user_id' => $usuarioRedefinicao->id,
            'type'    => 'magic-link-reset',
            'secret'  => $token,
            'extra'   => (string) $usuarioRedefinicao->versao_sessao,
            'expires' => Time::now()->addHours(1),
        ]);

        $this->withSession($_SESSION)->get('recuperar-senha/verificar?token=' . $token)
            ->assertRedirectTo('/reset-password');

        $this->assertTrue(auth()->loggedIn());
        $this->assertSame($usuarioAutenticado->id, auth()->user()?->id);
        $this->assertSame(
            [
                'usuario_id' => (int) $usuarioRedefinicao->id,
                'versao_sessao' => (int) $usuarioRedefinicao->versao_sessao,
            ],
            session()->getTempdata('autorizacaoRedefinicaoSenha')
        );

        $resposta = $this->enviarFormulario('reset-password', [
            'senha-nova' => 'NovaSenha@123',
            'confirmar-senha-nova' => 'NovaSenha@123',
            'usuario_id' => (string) $usuarioAutenticado->id,
        ]);

        $resposta->assertRedirectTo('/login');
        $this->assertTrue(auth()->loggedIn());
        $this->assertSame($usuarioAutenticado->id, auth()->user()?->id);
        $this->assertSame($senhaAutenticada, $this->buscarHashDaSenha());
        $this->assertFalse(password_verify('NovaSenha@123', $senhaRedefinicao));
        $this->assertTrue(password_verify('NovaSenha@123', $this->buscarHashDaSenha('alvo@example.com')));
        $this->assertNull(session()->getTempdata('autorizacaoRedefinicaoSenha'));
    }

    public function testCancelarRedefinicaoPreservaSessaoAutenticada(): void
    {
        $usuario = $this->cadastrarUsuario();
        $this->autorizarRedefinicao($usuario);

        $resposta = $this->enviarFormulario('reset-password/cancelar', []);

        $resposta->assertRedirectTo('/login');
        $this->assertTrue(auth()->loggedIn());
        $this->assertSame($usuario->id, auth()->user()?->id);
        $this->assertNull(session()->getTempdata('autorizacaoRedefinicaoSenha'));
    }

    public function testCancelarRemoveAutorizacaoTemporariaSemMudarSenha(): void
    {
        $this->cadastrarUsuario();
        $this->iniciarRedefinicaoTemporaria();
        session()->setTempdata('beforeLoginUrl', site_url('perfil'));
        $hashAnterior = $this->buscarHashDaSenha();

        $resposta = $this->enviarFormulario('reset-password/cancelar', []);

        $resposta->assertRedirectTo('/login');
        $this->assertFalse(auth()->loggedIn());
        $this->assertNull(session()->getTempdata('autorizacaoRedefinicaoSenha'));
        $this->assertSame(site_url('perfil'), session()->getTempdata('beforeLoginUrl'));
        $this->assertSame($hashAnterior, $this->buscarHashDaSenha());
        $this->withSession($_SESSION)->get('perfil')->assertRedirectTo('/login');
    }

    public function testRetornoAoLoginExigeCsrf(): void
    {
        $this->cadastrarUsuario();
        $this->iniciarRedefinicaoTemporaria();
        $this->expectException(SecurityException::class);

        $this->withSession($_SESSION)->post('reset-password/cancelar');
    }

    public function testRetornoAoLoginNaoAceitaGet(): void
    {
        $this->cadastrarUsuario();
        $this->iniciarRedefinicaoTemporaria();
        $this->expectException(PageNotFoundException::class);

        $this->withSession($_SESSION)->get('reset-password/cancelar');
    }

    public function testPerfilRecusaTokenCsrfInvalidoEmAjax(): void
    {
        $this->cadastrarUsuario();
        $this->expectException(SecurityException::class);

        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->withSession($_SESSION)->post('perfil/alterar-senha', [csrf_token() => 'invalido']);
    }

    public function testRetornoAoLoginNaoEncerraSessaoNormal(): void
    {
        $this->cadastrarUsuario();

        $this->enviarFormulario('reset-password/cancelar', [])->assertRedirectTo(site_url('/'));

        $this->assertTrue(auth()->loggedIn());
    }

    public function testExpiracaoDoMagicLinkNaoLiberaPaginasInternas(): void
    {
        $this->cadastrarUsuario();
        $this->iniciarRedefinicaoTemporaria();
        session()->removeTempdata('autorizacaoRedefinicaoSenha');

        $this->withSession($_SESSION)->get('perfil')->assertRedirectTo(site_url('login'));

        $this->assertFalse(auth()->loggedIn());
    }

    public function testErrosDoPerfilRetornamJsonECsrfRenovado(): void
    {
        $this->cadastrarUsuario();
        $this->ativarUsuarioAutenticado();
        $hashAnterior = $this->buscarHashDaSenha();

        $csrf = csrf_hash();

        foreach (
            [
            ['', 'NovaSenha@123', 'NovaSenha@123', 'SENHA_ATUAL_OBRIGATORIA'],
            [$this->senha, 'NovaSenha@123', 'OutraSenha@123', 'CONFIRMACAO_DIVERGENTE'],
            [$this->senha, 'curta', 'curta', 'SENHA_RECUSADA_PELO_SHIELD'],
            ] as [$atual, $nova, $confirmacao, $codigo]
        ) {
            $tokenAnterior = $csrf;
            $resposta = $this->executarAlteracaoPeloPerfil($atual, $nova, $confirmacao, $csrf);

            $resposta->assertStatus(422);
            $resposta->assertJSONFragment(['sucesso' => false, 'codigo' => $codigo]);
            $json = json_decode($resposta->getJSON(), true);
            $this->assertSame(csrf_hash(), $json['csrf']['hash']);
            $this->assertNotSame($tokenAnterior, $json['csrf']['hash']);
            $csrf = $json['csrf']['hash'];
            $this->assertSame($hashAnterior, $this->buscarHashDaSenha());
            $this->assertTrue(auth()->loggedIn());
            $resposta->assertSessionMissing('_ci_old_input');
        }
    }

    public function testFiltroContaAtivaBloqueiaRotaProtegidaForaDoGrupo(): void
    {
        $usuario = $this->cadastrarUsuario();
        $usuario->active = 0;
        $this->db->table('users')->where('id', $usuario->id)->update(['active' => 0]);
        $hashAnterior = $this->buscarHashDaSenha();

        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
        $resposta = $this->executarAlteracaoPeloPerfil($this->senha, 'NovaSenha@123', 'NovaSenha@123');

        $resposta->assertStatus(403);
        $resposta->assertJSONFragment(['codigo' => 'USUARIO_INDISPONIVEL']);
        $resposta->assertJSONFragment(['redirecionamento' => url_to('login')]);
        $this->assertArrayNotHasKey('csrf', json_decode($resposta->getJSON(), true));
        $mensagemContaInativa = 'Sua conta está inativa e sua sessão foi encerrada. '
            . 'Entre em contato com o administrador para reativação do acesso.';
        $resposta->assertSessionHas('error', $mensagemContaInativa);
        $this->assertSame($hashAnterior, $this->buscarHashDaSenha());
        $this->assertFalse(auth()->loggedIn());

        $paginaLogin = $this->withSession($_SESSION)->get('login');

        $paginaLogin->assertSee($mensagemContaInativa);
        $this->assertLessThan(
            strpos($paginaLogin->getBody(), '<form'),
            strpos($paginaLogin->getBody(), $mensagemContaInativa)
        );
    }
}
