<?php

declare(strict_types=1);

namespace Tests\Feature;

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

    public function testExcessoTentativasBloqueiaAposMaxTentativas(): void
    {
        $config = config(ConfirmacaoAdministrativa::class);
        $admin  = $this->criarOperadorComSenha(
            'admin.limite.tentativas',
            'SenhaCorreta@123'
        );
        $alvo = $this->criarConta('alvo.limite.tentativas', 'user');

        // Autentica o administrador apenas uma vez.
        $this->actingAs($admin);

        // Realiza as tentativas com a mesma sessão autenticada.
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
}
