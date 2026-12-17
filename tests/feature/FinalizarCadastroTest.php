<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\ConviteService;
use App\Models\ConviteModel;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Models\UserModel;
use Config\Services;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

final class FinalizarCadastroTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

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
    }

    protected function tearDown(): void
    {
        $this->resetServices();
        $_SESSION = [];
        $this->db->table('eventos_auditoria')->emptyTable();
        parent::tearDown();
    }

    public function testAcessoSemTokenExibeEstadoInvalido(): void
    {
        $resposta = $this->get('finalizar-cadastro');

        $resposta->assertOK();
        $resposta->assertSee('Finalize seu cadastro');
        $resposta->assertSee('Convite Inválido');
        $resposta->assertSee('Este link de convite não está disponível para utilização');
        $resposta->assertSee('Voltar ao login');
        $this->assertStringNotContainsString('<form', $resposta->getBody());
    }

    public function testAcessoComConviteValidoExibeFormularioCompletoEEmailSomenteLeitura(): void
    {
        $mockService = $this->createMock(ConviteService::class);
        $mockService->method('validarConvite')->willReturn([
            'sucesso'  => true,
            'tipo'     => 'sucesso',
            'codigo'   => 'CONVITE_VALIDO',
            'estado'   => 'valido',
            'mensagem' => 'Convite válido.',
            'dados'    => [
                'token'  => 'token-valido-123456',
                'email'  => 'convidado.teste@example.com',
                'grupos' => [
                    ['codigo' => 'user', 'rotulo' => 'Usuário (user)'],
                ],
            ],
        ]);
        Services::injectMock('conviteService', $mockService);

        $resposta = $this->get('finalizar-cadastro?token=token-valido-123456');

        $resposta->assertOK();
        $resposta->assertSee('Finalize seu cadastro');
        $this->assertStringContainsString('data-envio-unico="true"', $resposta->getBody());
        $resposta->assertSeeElement('input[name=' . csrf_token() . ']');

        // Campo Nome Completo
        $resposta->assertSeeElement('label[for=nome-completo]');
        $resposta->assertSeeElement('input[id=nome-completo]');

        // Campo E-mail em somente leitura e acessível por teclado (sem tabindex="-1")
        $resposta->assertSeeElement('label[for=email]');
        $resposta->assertSeeElement('input[id=email]');
        $this->assertStringContainsString('readonly', $resposta->getBody());
        $this->assertStringNotContainsString('tabindex="-1"', $resposta->getBody());
        $resposta->assertSee('convidado.teste@example.com');

        // Grupo padrão user
        $resposta->assertSee('Usuário (user)');

        // Campos de senha
        $resposta->assertSeeElement('label[for=senha]');
        $resposta->assertSeeElement('input[id=senha]');
        $resposta->assertSeeElement('label[for=confirmar-senha]');
        $resposta->assertSeeElement('input[id=confirmar-senha]');

        // Botões de alternância de senha
        $this->assertStringContainsString('data-toggle-senha="senha"', $resposta->getBody());
        $this->assertStringContainsString('data-toggle-senha="confirmar-senha"', $resposta->getBody());

        // Botões de submissão e retorno
        $resposta->assertSeeElement('button[id=btn-finalizar-cadastro]');
        $resposta->assertSee('Finalizar cadastro');
        $resposta->assertSee('Voltar ao login');
    }

    #[DataProvider('provedoresDeEmailDoConvite')]
    public function testFormularioNaoExigeNemSugereEmailInstitucional(string $email): void
    {
        $mockService = $this->createMock(ConviteService::class);
        $mockService->method('validarConvite')->willReturn([
            'sucesso'  => true,
            'tipo'     => 'sucesso',
            'codigo'   => 'CONVITE_VALIDO',
            'estado'   => 'valido',
            'mensagem' => 'Convite válido.',
            'dados'    => [
                'token'  => 'token-valido-123456',
                'email'  => $email,
                'grupos' => [
                    ['codigo' => 'user', 'rotulo' => 'Usuário (user)'],
                ],
            ],
        ]);
        Services::injectMock('conviteService', $mockService);

        $resposta = $this->get('finalizar-cadastro?token=token-valido-123456');

        $resposta->assertOK();
        $resposta->assertSee($email);
        $corpo = html_entity_decode((string) $resposta->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $this->assertMatchesRegularExpression('/<label for="email"[^>]*>\s*E-mail\s*<\/label>/', $corpo);
        $this->assertStringNotContainsString('E-mail institucional', $corpo);
        $this->assertStringNotContainsString('conta institucional', $corpo);
        $this->assertStringNotContainsString('email_institucional', $corpo);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function provedoresDeEmailDoConvite(): array
    {
        return [
            'Gmail'                 => ['convidado.teste@gmail.com'],
            'Outlook'               => ['convidado.teste@outlook.com'],
            'domínio institucional' => ['convidado.teste@ifro.edu.br'],
        ];
    }

    public function testAcessoComConviteValidoExibeMultiplosGruposSomenteLeitura(): void
    {
        $mockService = $this->createMock(ConviteService::class);
        $mockService->method('validarConvite')->willReturn([
            'sucesso'  => true,
            'tipo'     => 'sucesso',
            'codigo'   => 'CONVITE_VALIDO',
            'estado'   => 'valido',
            'mensagem' => 'Convite válido.',
            'dados'    => [
                'token'  => 'token-valido-multiplos',
                'email'  => 'coordenador.teste@example.com',
                'grupos' => [
                    ['codigo' => 'user', 'rotulo' => 'Usuário (user)'],
                    ['codigo' => 'admin', 'rotulo' => 'Administrador (admin)'],
                    ['codigo' => 'beta', 'rotulo' => 'Testador Beta (beta)'],
                ],
            ],
        ]);
        Services::injectMock('conviteService', $mockService);

        $resposta = $this->get('finalizar-cadastro?token=token-valido-multiplos');

        $resposta->assertOK();
        $resposta->assertSee('Usuário (user)');
        $resposta->assertSee('Administrador (admin)');
        $resposta->assertSee('Testador Beta (beta)');
        // Garante que não existem campos de edição de grupo
        $this->assertStringNotContainsString('<select', $resposta->getBody());
        $this->assertStringNotContainsString('name="grupos"', $resposta->getBody());
    }

    public function testAcessoComConviteExpiradoExibeCardAvisoESemFormulario(): void
    {
        $mockService = $this->createMock(ConviteService::class);
        $mockService->method('validarConvite')->willReturn([
            'sucesso'  => false,
            'tipo'     => 'regra_negocio',
            'codigo'   => 'CONVITE_EXPIRADO',
            'estado'   => 'expirado',
            'mensagem' => 'O prazo deste convite terminou.',
            'dados'    => null,
        ]);
        Services::injectMock('conviteService', $mockService);

        $resposta = $this->get('finalizar-cadastro?token=token-expirado');

        $resposta->assertOK();
        $resposta->assertSee('Convite Expirado');
        $resposta->assertSee('solicite um novo convite ao responsável');
        $resposta->assertSee('Voltar ao login');
        $this->assertStringNotContainsString('<form', $resposta->getBody());
        $this->assertStringNotContainsString('name="password"', $resposta->getBody());
    }

    public function testAcessoComConviteJaUtilizadoExibeCardComBotaoIrParaLogin(): void
    {
        $mockService = $this->createMock(ConviteService::class);
        $mockService->method('validarConvite')->willReturn([
            'sucesso'  => false,
            'tipo'     => 'regra_negocio',
            'codigo'   => 'CONVITE_UTILIZADO',
            'estado'   => 'utilizado',
            'mensagem' => 'Este convite já foi utilizado.',
            'dados'    => null,
        ]);
        Services::injectMock('conviteService', $mockService);

        $resposta = $this->get('finalizar-cadastro?token=token-utilizado');

        $resposta->assertOK();
        $resposta->assertSee('Convite Já Utilizado');
        $resposta->assertSee('Ir para o login');
        $this->assertStringNotContainsString('<form', $resposta->getBody());
        $this->assertStringNotContainsString('name="password"', $resposta->getBody());
    }

    public function testAcessoComErroTemporarioExibeMensagemSemDetalhesTecnicos(): void
    {
        $mockService = $this->createMock(ConviteService::class);
        $mockService->method('validarConvite')->willReturn([
            'sucesso'  => false,
            'tipo'     => 'inesperado',
            'codigo'   => 'ERRO_TEMPORARIO',
            'estado'   => 'erro_temporario',
            'mensagem' => 'Instabilidade momentânea.',
            'dados'    => null,
        ]);
        Services::injectMock('conviteService', $mockService);

        $resposta = $this->get('finalizar-cadastro?token=token-erro');

        $resposta->assertOK();
        $resposta->assertSee('Instabilidade Temporária');
        $resposta->assertDontSee('Exception');
        $resposta->assertDontSee('Stack trace');
        $this->assertStringNotContainsString('name="password"', $resposta->getBody());
    }

    public function testSubmissaoComCamposVaziosFalhaValidacao(): void
    {
        $resposta = $this->post('finalizar-cadastro', [
            'token'            => '',
            'nome_completo'    => '',
            'password'         => '',
            'password_confirm' => '',
            csrf_token()       => csrf_hash(),
        ]);

        $resposta->assertSessionHas('errors');
        $erros = session('errors');
        $this->assertArrayHasKey('nome_completo', $erros);
        $this->assertArrayHasKey('password', $erros);
        $this->assertArrayHasKey('password_confirm', $erros);
    }

    public function testSubmissaoComNomeInvalidoFalhaValidacao(): void
    {
        $resposta = $this->post('finalizar-cadastro', [
            'token'            => 'token-valido-123456',
            'nome_completo'    => 'Nome <script>alert(1)</script>',
            'password'         => 'SenhaForte@123',
            'password_confirm' => 'SenhaForte@123',
            csrf_token()       => csrf_hash(),
        ]);

        $resposta->assertSessionHas('errors');
        $erros = session('errors');
        $this->assertArrayHasKey('nome_completo', $erros);
        $this->assertStringContainsString('caracteres inválidos', $erros['nome_completo']);
    }

    public function testSubmissaoComSenhasDivergentesFalhaValidacao(): void
    {
        $resposta = $this->post('finalizar-cadastro', [
            'token'            => 'token-valido-123456',
            'nome_completo'    => 'Nome Válido Com Acentuação É',
            'password'         => 'SenhaForte@123',
            'password_confirm' => 'SenhaDiferente@999',
            csrf_token()       => csrf_hash(),
        ]);

        $resposta->assertSessionHas('errors');
        $erros = session('errors');
        $this->assertArrayHasKey('password_confirm', $erros);
        $this->assertSame('As senhas informadas não correspondem.', $erros['password_confirm']);
    }

    public function testFalhaNaConclusaoRetornaMensagemDoServicoSemSucesso(): void
    {
        $mockService = $this->createMock(ConviteService::class);
        $mockService->method('validarConvite')->willReturn([
            'sucesso'  => true,
            'tipo'     => 'sucesso',
            'codigo'   => 'CONVITE_VALIDO',
            'estado'   => ConviteService::ESTADO_VALIDO,
            'mensagem' => 'Convite válido.',
            'dados'    => null,
        ]);
        $mockService->method('concluirCadastro')->willReturn([
            'sucesso'  => false,
            'tipo'     => 'inesperado',
            'codigo'   => 'CADASTRO_FALHOU',
            'mensagem' => 'Não foi possível concluir o cadastro. Tente novamente.',
        ]);
        Services::injectMock('conviteService', $mockService);

        $resposta = $this->post('finalizar-cadastro', [
            'token'            => 'token-valido-123456',
            'nome_completo'    => 'Maria da Silva Araujo',
            'password'         => 'SenhaSegura@2026',
            'password_confirm' => 'SenhaSegura@2026',
            csrf_token()       => csrf_hash(),
        ]);

        $this->assertNull(session('message'));
        $resposta->assertSessionHas('error');
        $this->assertStringContainsString('Não foi possível concluir', session('error'));
        $this->assertNull(old('password'));
        $this->assertNull(old('password_confirm'));
        $pagina = $this->withSession($_SESSION)->get('finalizar-cadastro?token=token-valido-123456');

        $pagina->assertOK();
        $this->assertStringContainsString('value="Maria da Silva Araujo"', $pagina->getBody());
        $this->assertStringNotContainsString('SenhaSegura@2026', $pagina->getBody());
    }

    public function testSubmissaoComTokenIndisponivelRetornaErroDoServico(): void
    {
        $mockService = $this->createMock(ConviteService::class);
        $mockService->method('validarConvite')->willReturn([
            'sucesso'  => false,
            'tipo'     => 'regra_negocio',
            'codigo'   => 'CONVITE_INDISPONIVEL',
            'estado'   => ConviteService::ESTADO_INVALIDO,
            'mensagem' => 'Este convite não está disponível para utilização.',
            'dados'    => null,
        ]);
        $mockService->expects($this->once())->method('concluirCadastro')->willReturn([
            'sucesso' => false,
            'tipo' => 'regra_negocio',
            'codigo' => 'CONVITE_INDISPONIVEL',
            'mensagem' => 'Este convite não está disponível para utilização.',
        ]);
        Services::injectMock('conviteService', $mockService);

        $resposta = $this->post('finalizar-cadastro', [
            'token'            => 'token-indisponivel-123',
            'nome_completo'    => 'Maria da Silva Araújo',
            'password'         => 'SenhaSegura@2026',
            'password_confirm' => 'SenhaSegura@2026',
            csrf_token()       => csrf_hash(),
        ]);

        $resposta->assertRedirectTo(site_url('finalizar-cadastro?token=token-indisponivel-123'));
        $resposta->assertSessionHas('error');
        $this->assertSame('Este convite não está disponível para utilização.', session('error'));
    }

    public function testSubmissaoComSucessoRedirecionaParaLoginComMensagem(): void
    {
        $mockService = $this->createMock(ConviteService::class);
        $mockService->method('validarConvite')->willReturn([
            'sucesso'  => true,
            'tipo'     => 'sucesso',
            'codigo'   => 'CONVITE_VALIDO',
            'estado'   => ConviteService::ESTADO_VALIDO,
            'mensagem' => 'Convite válido.',
            'dados'    => null,
        ]);
        $mockService->method('concluirCadastro')->willReturn([
            'sucesso'  => true,
            'tipo'     => 'sucesso',
            'codigo'   => 'CADASTRO_CONCLUIDO',
            'mensagem' => 'Cadastro concluído com sucesso! Acesse sua conta.',
        ]);
        Services::injectMock('conviteService', $mockService);

        $resposta = $this->post('finalizar-cadastro', [
            'token'            => 'token-valido-123456',
            'nome_completo'    => 'Maria da Silva Araújo',
            'password'         => 'SenhaSegura@2026',
            'password_confirm' => 'SenhaSegura@2026',
            csrf_token()       => csrf_hash(),
        ]);

        $resposta->assertRedirectTo(site_url('login'));
        $this->assertSame('Cadastro concluído com sucesso! Acesse sua conta.', session('success'));
    }

    public function testAcessoComConvitePersistidoExibeFormularioValido(): void
    {
        $usuarios = model(UserModel::class);
        $usuarios->save(new User(['username' => 'emissor-teste', 'active' => true]));
        $this->assertNotFalse(model(ConviteModel::class)->insert([
            'emissor_id' => $usuarios->getInsertID(),
            'email' => 'convidado.teste@ifro.edu.br',
            'email_pendente' => 'convidado.teste@ifro.edu.br',
            'token_hash' => hash('sha256', 'token-adaptado-valido-123'),
            'status' => 'pendente',
            'expira_em' => date('Y-m-d H:i:s', time() + 1800),
            'grupos' => json_encode(['user'], JSON_THROW_ON_ERROR),
        ]));

        $resposta = $this->get('finalizar-cadastro?token=token-adaptado-valido-123');

        $resposta->assertOK();
        $resposta->assertSee('Finalize seu cadastro');
        $resposta->assertSee('convidado.teste@ifro.edu.br');
        $resposta->assertSee('Usuário (user)');
        $resposta->assertSeeElement('input[id=senha]');
        $resposta->assertSeeElement('input[id=confirmar-senha]');
        $this->assertStringNotContainsString('tabindex="-1"', $resposta->getBody());
    }

    public function testAcessoComTokenNaoEncontradoExibeEstadoInvalido(): void
    {
        $resposta = $this->get('finalizar-cadastro?token=token-sem-integracao-123');

        $resposta->assertOK();
        $resposta->assertSee('Convite Inválido');
    }

    public function testAliasConviteFinalizarCarregaMesmaInterface(): void
    {
        $resposta = $this->get('convite/finalizar');

        $resposta->assertOK();
        $resposta->assertSee('Finalize seu cadastro');
    }

    public function testFalhaDeValidacaoNaoRepopulaSenhas(): void
    {
        $mockService = $this->createMock(ConviteService::class);
        $mockService->method('validarConvite')->willReturn([
            'sucesso'  => true,
            'tipo'     => 'sucesso',
            'codigo'   => 'CONVITE_VALIDO',
            'estado'   => 'valido',
            'mensagem' => 'Convite válido.',
            'dados'    => [
                'token'  => 'token-valido-123456',
                'email'  => 'convidado.teste@example.com',
                'grupos' => [['codigo' => 'user', 'rotulo' => 'Usuário (user)']],
            ],
        ]);
        Services::injectMock('conviteService', $mockService);

        // Submissão com erro
        $resposta = $this->post('finalizar-cadastro', [
            'token'            => 'token-valido-123456',
            'nome_completo'    => 'Nome 123',
            'password'         => 'SenhaForte@123',
            'password_confirm' => 'SenhaForte@123',
            csrf_token()       => csrf_hash(),
        ]);
        $resposta->assertSessionHas('errors');
        $this->assertNull(old('password'));
        $this->assertNull(old('password_confirm'));

        // Carrega a tela com o erro na sessão
        $resposta = $this->withSession($_SESSION)->get('finalizar-cadastro?token=token-valido-123456');

        $resposta->assertOK();
        $this->assertStringContainsString('value="Nome 123"', $resposta->getBody());
        $this->assertStringNotContainsString('SenhaForte@123', $resposta->getBody());
    }

    /** @return array<string, array{string}> */
    public static function senhasCurtas(): array
    {
        return [
            'três letras' => ['Bob'],
            // Onze caracteres ao todo e sete sem os espaços das pontas, que o Shield não conta.
            'completada com espaços' => ['  Bob1234  '],
        ];
    }

    #[DataProvider('senhasCurtas')]
    public function testSenhaCurtaInformaOsDoisCamposEMantemOConvitePendente(string $senha): void
    {
        $token = $this->criarConvitePendente('convidado.curta@example.com');

        $resposta = $this->enviarCadastro($token, $senha);

        $resposta->assertRedirect();
        $erros = session('errors');
        $this->assertSame('A senha deve ter pelo menos 8 caracteres.', $erros['password']);
        $this->assertSame('A confirmação deve ter pelo menos 8 caracteres.', $erros['password_confirm']);
        $this->assertNull(old('password'));
        $this->assertNull(old('password_confirm'));
        $this->seeInDatabase('convites', ['token_hash' => hash('sha256', $token), 'status' => 'pendente']);
        $this->dontSeeInDatabase('auth_identities', ['secret' => 'convidado.curta@example.com']);

        $pagina = $this->withSession($_SESSION)->get('finalizar-cadastro?token=' . $token);
        $corpo = html_entity_decode((string) $pagina->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $pagina->assertOK();
        $this->assertStringContainsString('A senha deve ter pelo menos 8 caracteres.', $corpo);
        $this->assertStringContainsString('value="Maria da Silva"', $corpo);
    }

    public function testSenhaComOitoCaracteresEntreEspacosContinuaAceita(): void
    {
        $token = $this->criarConvitePendente('convidado.limite@example.com');

        $resposta = $this->enviarCadastro($token, '  Xq7!vK2m  ');

        $resposta->assertRedirectTo(site_url('login'));
        $this->seeInDatabase('auth_identities', ['secret' => 'convidado.limite@example.com']);
    }

    #[DataProvider('senhasRecusadasPelaPolitica')]
    public function testSenhaRecusadaPelaPoliticaApontaOCampoSenha(string $senha): void
    {
        $token = $this->criarConvitePendente('convidado.fraca@example.com');

        $resposta = $this->enviarCadastro($token, $senha);

        $resposta->assertRedirectTo(site_url('finalizar-cadastro?token=' . $token));
        $this->assertStringContainsString('requisitos de segurança', session('errors')['password']);
        $this->assertNull(session('error'));
        $this->seeInDatabase('convites', ['token_hash' => hash('sha256', $token), 'status' => 'pendente']);
        $this->dontSeeInDatabase('auth_identities', ['secret' => 'convidado.fraca@example.com']);
        $this->dontSeeInDatabase('eventos_auditoria', ['acao' => 'concluir_cadastro']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function senhasRecusadasPelaPolitica(): array
    {
        return [
            'senha comum'              => ['password'],
            'senha com dados pessoais' => ['convidado.fraca@example.com'],
        ];
    }

    public function testDepoisDeSenhaRecusadaONovoEnvioComSenhaForteConcluiOCadastro(): void
    {
        $token = $this->criarConvitePendente('convidado.retorno@example.com');
        $this->enviarCadastro($token, 'password');

        $resposta = $this->withSession($_SESSION)->enviarCadastro($token, 'Tr1lha-Verde-92-Lua');

        $resposta->assertRedirectTo(site_url('login'));
        $this->seeInDatabase('convites', ['token_hash' => hash('sha256', $token), 'status' => 'consumido']);
        $this->seeInDatabase('auth_identities', ['secret' => 'convidado.retorno@example.com']);
    }

    /**
     * @param list<string>|string $senha
     */
    #[DataProvider('senhasSemTextoUtil')]
    public function testSenhaEmListaOuSoComEspacosViraErroDeValidacao(array|string $senha): void
    {
        $resposta = $this->enviarCadastro('token-valido-123456', $senha);

        $resposta->assertRedirect();
        $this->assertSame('Informe a senha.', session('errors')['password']);
        $this->assertSame('Confirme a senha.', session('errors')['password_confirm']);
    }

    /**
     * @return array<string, array{0: list<string>|string}>
     */
    public static function senhasSemTextoUtil(): array
    {
        return [
            'lista no lugar de texto' => [['Bob']],
            'somente espaços'         => ['        '],
        ];
    }

    private function criarConvitePendente(string $email): string
    {
        $usuarios = model(UserModel::class);
        $usuarios->save(new User(['username' => 'emissor-teste', 'active' => true]));
        $token = 'token-' . bin2hex(random_bytes(16));
        $this->assertNotFalse(model(ConviteModel::class)->insert([
            'emissor_id' => $usuarios->getInsertID(),
            'email' => $email,
            'email_pendente' => $email,
            'token_hash' => hash('sha256', $token),
            'status' => 'pendente',
            'expira_em' => date('Y-m-d H:i:s', time() + 1800),
            'grupos' => json_encode(['user'], JSON_THROW_ON_ERROR),
        ]));

        return $token;
    }

    /**
     * @param list<string>|string $senha
     */
    private function enviarCadastro(string $token, array|string $senha): TestResponse
    {
        return $this->post('finalizar-cadastro', [
            'token'            => $token,
            'nome_completo'    => 'Maria da Silva',
            'password'         => $senha,
            'password_confirm' => $senha,
            csrf_token()       => csrf_hash(),
        ]);
    }
}
