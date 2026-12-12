<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\RedefinirSenhaService;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Models\UserModel;
use CodeIgniter\Shield\Test\AuthenticationTesting;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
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
            ->post($this->endpointParaUsuario((int) $alvo->id), [
                csrf_token()  => csrf_hash(),
                'senha_admin' => 'SenhaCorreta@123',
            ]);

        $resposta->assertRedirect();
        $this->assertNotSame(200, $resposta->response()->getStatusCode());

        $this->dontSeeInDatabase('auth_identities', [
            'user_id' => $alvo->id,
            'type'    => 'magic-link',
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

        $emailConfig = config('Email');
        $emailConfig->protocol    = 'smtp';
        $emailConfig->SMTPHost    = '127.0.0.1';
        $emailConfig->SMTPPort    = 1;
        $emailConfig->SMTPTimeout = 1;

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

        // configure-o aqui antes do POST para evitar envio SMTP externo real.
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
    }
}
