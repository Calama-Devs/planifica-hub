<?php

declare(strict_types=1);

namespace Tests\Unit;

use Closure;
use App\Models\ConviteModel;
use App\Models\EventoAuditoriaModel;
use App\Models\UsuarioAutenticacaoModel;
use App\Services\AuditoriaService;
use App\Services\ConviteService;
use Config\Auth;
use Config\Email as EmailConfig;
use CodeIgniter\Config\BaseService;
use CodeIgniter\Config\Factories;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Email\Email;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Models\UserModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class ConviteServiceTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace = [
        'CodeIgniter\Shield',
        'CodeIgniter\Settings',
        'App',
    ];

    private ConviteModel $conviteModel;
    private int $operadorId;

    protected function setUp(): void
    {
        $this->resetServices();
        parent::setUp();

        $this->conviteModel = model(ConviteModel::class);
        $this->operadorId   = $this->criarUsuario('admin');
        auth()->login(auth()->getProvider()->findById($this->operadorId));

        $configuracaoEmail            = config(EmailConfig::class);
        $configuracaoEmail->fromEmail = 'nao-responda@ifro.edu.br';
        $configuracaoEmail->fromName  = 'PlanIFica Hub';
    }

    protected function tearDown(): void
    {
        auth()->logout();
        Factories::reset('models');
        $this->db->table('eventos_auditoria')->emptyTable();

        parent::tearDown();
    }

    public function testConviteModelRecusaEnderecoDeEmailInvalido(): void
    {
        $resultado = $this->conviteModel->insert([
            'emissor_id' => $this->operadorId,
            'email' => 'endereco-invalido',
            'email_pendente' => 'endereco-invalido',
            'token_hash' => hash('sha256', 'token-institucional-invalido'),
            'status' => 'pendente',
            'expira_em' => date('Y-m-d H:i:s', time() + 1800),
            'grupos' => json_encode(['user'], JSON_THROW_ON_ERROR),
        ]);

        $this->assertFalse($resultado);
        $this->assertArrayHasKey('email', $this->conviteModel->errors());
    }

    public function testConviteModelAceitaEnderecosDeDiferentesDominios(): void
    {
        $enderecos = [
            'pessoa@example.com',
            'contato@example.org',
            'usuario@outro.edu.br',
            'pessoa@gmail.com',
            'pessoa@outlook.com',
        ];

        foreach ($enderecos as $indice => $email) {
            $resultado = $this->conviteModel->insert([
                'emissor_id' => $this->operadorId,
                'email' => $email,
                'email_pendente' => $email,
                'token_hash' => hash('sha256', 'token-dominio-' . $indice),
                'status' => 'pendente',
                'expira_em' => date('Y-m-d H:i:s', time() + 1800),
                'grupos' => json_encode(['user'], JSON_THROW_ON_ERROR),
            ]);

            $this->assertNotFalse($resultado);
        }
    }

    public function testConclusaoComSessaoAtivaOrientaSairOuUsarJanelaAnonima(): void
    {
        $resultado = (new ConviteService())->concluirCadastro([
            'token' => 'token-teste-123456',
            'nome_completo' => 'Pessoa de Teste',
            'password' => 'SenhaSegura#987654',
            'password_confirm' => 'SenhaSegura#987654',
        ]);

        $this->assertSame('SESSAO_ATIVA', $resultado['codigo']);
        $this->assertStringContainsString('Saia dessa conta', $resultado['mensagem']);
        $this->assertStringContainsString('janela anônima', $resultado['mensagem']);
    }

    public function testConviteModelRejeitaDadosEstruturalmenteInvalidos(): void
    {
        $resultado = $this->conviteModel->insert([
            'emissor_id'    => $this->operadorId,
            'email'          => 'invalido@ifro.edu.br',
            'email_pendente' => 'invalido@ifro.edu.br',
            'token_hash'     => str_repeat('z', 64),
            'status'         => 'preparado',
            'expira_em'      => 'data inválida',
        ]);

        $this->assertFalse($resultado);
        $this->assertNotEmpty($this->conviteModel->errors());
    }

    public function testRecusaContaJaCadastrada(): void
    {
        $usuarioId = $this->criarUsuario('user');
        $usuario   = model(UserModel::class)->findById($usuarioId);
        $usuario->createEmailIdentity(['email' => 'existente@ifro.edu.br', 'password' => 'SenhaFicticia123!']);

        $resultado = (new ConviteService())->emitirConvite('existente@ifro.edu.br');

        $this->assertSame('CONVITE_CONTA_EXISTENTE', $resultado['codigo']);
    }

    public function testRecusaOperadorSemPermissao(): void
    {
        $usuarioId = $this->criarUsuario('user');
        auth()->logout();
        auth()->login(auth()->getProvider()->findById($usuarioId));

        $resultado = (new ConviteService())->emitirConvite('sem-permissao@ifro.edu.br');

        $this->assertSame('CONTAS_SEM_PERMISSAO', $resultado['codigo']);
    }

    public function testRecusaEmissaoQuandoRemetenteNaoEstaConfigurado(): void
    {
        config(EmailConfig::class)->fromEmail = '';

        $resultado = (new ConviteService())->emitirConvite('sem-remetente@ifro.edu.br');

        $this->assertSame('CONVITE_REMETENTE_INVALIDO', $resultado['codigo']);
        $this->assertSame('inesperado', $resultado['tipo']);
        $this->assertSame(0, $this->conviteModel->countAllResults());
    }

    public function testUsaRemetenteDaConfiguracaoEmailCarregada(): void
    {
        $mensagem          = '';
        $remetenteRecebido = [];
        $this->configurarEmail(
            true,
            $mensagem,
            null,
            static function (string $email, string $nome) use (&$remetenteRecebido): void {
                $remetenteRecebido = [$email, $nome];
            }
        );

        $resultado = (new ConviteService())->emitirConvite('remetente@ifro.edu.br');

        $this->assertTrue($resultado['sucesso']);
        $this->assertSame(['nao-responda@ifro.edu.br', 'PlanIFica Hub'], $remetenteRecebido);
    }

    public function testRegistraGruposPadraoEHashDoTokenComValidadeDeTrintaMinutos(): void
    {
        $mensagem = '';
        $this->configurarEmail(true, $mensagem);

        $resultado = (new ConviteService())->emitirConvite('token@ifro.edu.br');
        $convite   = $this->conviteModel->where('email', 'token@ifro.edu.br')->first();
        preg_match('/href="([^"]*token=([^"&]+))"/', html_entity_decode($mensagem, ENT_QUOTES, 'UTF-8'), $partes);
        $link  = $partes[1] ?? '';
        $token = rawurldecode($partes[2] ?? '');

        $this->assertTrue($resultado['sucesso']);
        $this->assertSame('CONVITE_ENVIO_ACEITO', $resultado['codigo']);
        $this->assertNotSame('', $link);
        $this->assertStringContainsString($link, $mensagem);
        $this->assertSame(hash('sha256', $token), $convite['token_hash']);
        $this->assertStringNotContainsString($token, json_encode($convite, JSON_THROW_ON_ERROR));
        $this->assertSame(64, strlen($convite['token_hash']));
        $this->assertSame($this->operadorId, (int) $convite['emissor_id']);
        $this->assertSame(['user'], json_decode($convite['grupos'], true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame('pendente', $convite['status']);
        $this->assertSame(1800, strtotime($convite['expira_em']) - strtotime($convite['created_at']));
    }

    public function testPermiteSelecionarGruposValidosParaAdministradorDeAcessos(): void
    {
        $mensagem = '';
        $this->configurarEmail(true, $mensagem);
        $superadminId = $this->criarUsuario('superadmin');
        auth()->logout();
        auth()->login(auth()->getProvider()->findById($superadminId));

        $resultado = (new ConviteService())->emitirConvite(
            'grupos-validos@ifro.edu.br',
            ['admin', 'beta']
        );
        $convite = $this->conviteModel->where('email', 'grupos-validos@ifro.edu.br')->first();

        $this->assertTrue($resultado['sucesso']);
        $this->assertSame(['admin', 'beta'], json_decode($convite['grupos'], true, 512, JSON_THROW_ON_ERROR));
    }

    public function testRecusaGrupoInexistente(): void
    {
        $superadminId = $this->criarUsuario('superadmin');
        auth()->logout();
        auth()->login(auth()->getProvider()->findById($superadminId));

        $resultado = (new ConviteService())->emitirConvite(
            'grupo-invalido@ifro.edu.br',
            ['inexistente']
        );

        $this->assertSame('CONVITE_GRUPO_INVALIDO', $resultado['codigo']);
        $this->assertSame(0, $this->conviteModel->countAllResults());
    }

    public function testImpedeAdministradorDeContasDeElevarPrivilegiosPorGrupo(): void
    {
        $resultado = (new ConviteService())->emitirConvite(
            'elevacao@ifro.edu.br',
            ['admin', 'superadmin']
        );

        $this->assertSame('CONVITE_GRUPOS_SEM_PERMISSAO', $resultado['codigo']);
        $this->assertSame(0, $this->conviteModel->countAllResults());
    }

    public function testUsaProviderDeAutenticacaoCompativelComShield(): void
    {
        $this->assertSame(UsuarioAutenticacaoModel::class, config(Auth::class)->userProvider);
        $this->assertInstanceOf(UsuarioAutenticacaoModel::class, auth()->getProvider());
        $this->assertInstanceOf(UserModel::class, auth()->getProvider());
    }

    public function testAuditaEmissaoComOperadorSemDadosSensiveis(): void
    {
        $mensagem = '';
        $auditoriaRegistradaNoEnvio = false;
        $conviteEnviadoNoEnvio      = false;
        $this->configurarEmail(
            true,
            $mensagem,
            function () use (&$auditoriaRegistradaNoEnvio, &$conviteEnviadoNoEnvio): void {
                $auditoriaRegistradaNoEnvio = model(EventoAuditoriaModel::class)
                    ->where('acao', 'emitir_convite')
                    ->countAllResults() > 0;
                $conviteEnviadoNoEnvio = model(ConviteModel::class)
                    ->where('email', 'auditado@ifro.edu.br')
                    ->first()['status'] === 'pendente';
            }
        );

        $resultado = (new ConviteService())->emitirConvite('auditado@ifro.edu.br');
        $convite   = $this->conviteModel->where('email', 'auditado@ifro.edu.br')->first();
        $evento    = model(EventoAuditoriaModel::class)->where('acao', 'emitir_convite')->first();

        $this->assertTrue($resultado['sucesso']);
        $this->assertNotNull($evento);
        $this->assertSame($this->operadorId, (int) $evento['usuario_id']);
        $this->assertSame((string) $convite['id'], $evento['entidade_id']);
        $this->assertSame('concluida', $evento['resultado']);
        $this->assertTrue($auditoriaRegistradaNoEnvio);
        $this->assertTrue($conviteEnviadoNoEnvio);
        $this->assertStringNotContainsString('auditado@ifro.edu.br', $evento['descricao']);
        $this->assertStringNotContainsString('auditado@ifro.edu.br', $mensagem);

        auth()->logout();
    }

    public function testFalhaNaAuditoriaImpedeEnvioDoConvite(): void
    {
        $mensagem = '';
        $envios = 0;
        $this->configurarEmail(true, $mensagem, static function () use (&$envios): void {
            $envios++;
        });
        $auditoria = $this->createMock(AuditoriaService::class);
        $auditoria->expects($this->once())
            ->method('registrar')
            ->willThrowException(new RuntimeException('Falha simulada na auditoria.'));

        $resultado = (new ConviteService($auditoria))->emitirConvite('rollback@ifro.edu.br');
        $convite   = $this->conviteModel->where('email', 'rollback@ifro.edu.br')->first();

        $this->assertSame('CONVITE_PREPARO_FALHOU', $resultado['codigo']);
        $this->assertNull($convite);
        $this->assertSame(0, model(EventoAuditoriaModel::class)->countAllResults());
        $this->assertSame(0, $envios);
    }

    public function testExpiraConviteQuandoTransporteRetornaResultadoIncerto(): void
    {
        $mensagem = '';
        $this->configurarEmail(false, $mensagem);
        $auditoria = $this->createMock(AuditoriaService::class);
        $eventos = [];
        $auditoria->expects($this->exactly(2))
            ->method('registrar')
            ->willReturnCallback(static function (array $evento) use (&$eventos): void {
                $eventos[] = $evento;
            });

        $resultado = (new ConviteService($auditoria))->emitirConvite('email-falhou@ifro.edu.br');
        $convite   = $this->conviteModel->where('email', 'email-falhou@ifro.edu.br')->first();

        $this->assertSame('CONVITE_ENVIO_FALHOU', $resultado['codigo']);
        $this->assertSame('expirado', $convite['status']);
        $this->assertSame(0, model(EventoAuditoriaModel::class)->countAllResults());
        $this->assertSame('concluida', $eventos[0]['resultado']);
        $this->assertSame('erro', $eventos[1]['resultado']);
        $this->assertArrayNotHasKey('email', $eventos[0]);
        $this->assertArrayNotHasKey('token', $eventos[0]);
    }

    public function testExpiraConviteEPreservaAuditoriaQuandoTransporteRetornaFalse(): void
    {
        $mensagem = '';
        $this->configurarEmail(false, $mensagem);

        $resultado = (new ConviteService())->emitirConvite('falha@ifro.edu.br');
        $convite   = $this->conviteModel->where('email', 'falha@ifro.edu.br')->first();

        $this->assertSame('CONVITE_ENVIO_FALHOU', $resultado['codigo']);
        $this->assertSame('expirado', $convite['status']);
        $this->assertSame(2, model(EventoAuditoriaModel::class)->countAllResults());
    }

    public function testRecusaConvitePendenteValidoParaMesmoEmail(): void
    {
        $mensagem = '';
        $this->configurarEmail(true, $mensagem);
        $service = new ConviteService();

        $service->emitirConvite('duplicado@ifro.edu.br');
        $resultado = $service->emitirConvite('DUPLICADO@ifro.edu.br');

        $this->assertSame('CONVITE_PENDENTE', $resultado['codigo']);
        $this->assertCount(1, $this->conviteModel->findAll());
    }

    public function testPermiteNovoConviteAposExpiracao(): void
    {
        $agora = date('Y-m-d H:i:s');
        $email = 'expirado@ifro.edu.br';
        $tokenHash = hash('sha256', 'expirado');
        $expiraEm = date('Y-m-d H:i:s', strtotime('-1 minute'));
        $this->conviteModel->insert([
            'emissor_id'    => $this->operadorId,
            'email'          => $email,
            'email_pendente' => $email,
            'token_hash'      => $tokenHash,
            'status'         => 'pendente',
            'expira_em'      => $expiraEm,
        ]);
        $mensagem = '';
        $this->configurarEmail(true, $mensagem);

        $resultado = (new ConviteService())->emitirConvite($email);
        $convites  = $this->conviteModel->orderBy('id')->findAll();

        $this->assertTrue($resultado['sucesso']);
        $this->assertSame('expirado', $convites[0]['status']);
        $this->assertNull($convites[0]['email_pendente']);
        $this->assertSame($email, $convites[0]['email']);
        $this->assertSame($tokenHash, $convites[0]['token_hash']);
        $this->assertSame($expiraEm, $convites[0]['expira_em']);
        $this->assertSame('pendente', $convites[1]['status']);
        $this->assertGreaterThanOrEqual(strtotime($agora), strtotime($convites[1]['expira_em']) - 1800);
    }

    public function testPreservaConviteQuandoTransporteLancaExcecao(): void
    {
        $arquivoLog = WRITEPATH . 'logs/log-' . date('Y-m-d') . '.log';
        $tamanhoLogInicial = is_file($arquivoLog) ? filesize($arquivoLog) : 0;

        $mensagem = '';
        $this->configurarEmail(true, $mensagem, static function (): void {
            throw new RuntimeException('Falha simulada no transporte de e-mail.');
        });

        $resultado = (new ConviteService())->emitirConvite('transporte-excecao@ifro.edu.br');
        $convite = $this->conviteModel->where('email', 'transporte-excecao@ifro.edu.br')->first();

        $this->assertSame('CONVITE_ENVIO_FALHOU', $resultado['codigo']);
        $this->assertSame('expirado', $convite['status']);
        $this->assertSame(2, model(EventoAuditoriaModel::class)->countAllResults());
        $conteudoLog = file_get_contents($arquivoLog);
        $this->assertIsString($conteudoLog);
        $log = substr($conteudoLog, $tamanhoLogInicial);
        $this->assertStringContainsString('Operador ' . $this->operadorId, $log);
        $this->assertStringContainsString(RuntimeException::class, $log);
        $this->assertStringNotContainsString('transporte-excecao@ifro.edu.br', $log);
        $this->assertStringNotContainsString($convite['token_hash'], $log);
    }

    public function testNaoPersisteConviteNemAuditoriaQuandoPersistenciaFalha(): void
    {
        $mensagem = '';
        $envios = 0;
        $this->configurarEmail(true, $mensagem, static function () use (&$envios): void {
            $envios++;
        });
        $convites = new class ($this->db) extends ConviteModel {
            public function insert($row = null, bool $returnID = true)
            {
                return false;
            }
        };
        Factories::injectMock('models', ConviteModel::class, $convites);

        $resultado = (new ConviteService())->emitirConvite('persistencia-falhou@ifro.edu.br');

        $this->assertSame('CONVITE_PREPARO_FALHOU', $resultado['codigo']);
        $this->assertSame(0, $this->db->table('convites')->countAllResults());
        $this->assertSame(0, model(EventoAuditoriaModel::class)->countAllResults());
        $this->assertSame(0, $envios);
    }

    public function testReenvioRecusaSemPermissao(): void
    {
        $usuarioId = $this->criarUsuario('user');
        auth()->logout();
        auth()->login(auth()->getProvider()->findById($usuarioId));

        $resultado = (new ConviteService())->reenviarConvite(1);

        $this->assertSame('CONTAS_SEM_PERMISSAO', $resultado['codigo']);
    }

    public function testReenvioRecusaConviteInexistente(): void
    {
        $resultado = (new ConviteService())->reenviarConvite(999999);

        $this->assertSame('CONVITE_NAO_ENCONTRADO', $resultado['codigo']);
        $this->assertSame('nao_encontrado', $resultado['tipo']);
    }

    public function testReenvioRecusaConviteConsumido(): void
    {
        $conviteId = (int) $this->conviteModel->insert([
            'emissor_id'    => $this->operadorId,
            'email'          => 'consumido@ifro.edu.br',
            'email_pendente' => null,
            'token_hash'      => hash('sha256', 'consumido'),
            'status'         => 'consumido',
            'expira_em'      => date('Y-m-d H:i:s', time() + 1800),
        ], true);

        $resultado = (new ConviteService())->reenviarConvite($conviteId);

        $this->assertSame('CONVITE_NAO_REENVIVEL', $resultado['codigo']);
        $this->assertSame('regra_negocio', $resultado['tipo']);
    }

    public function testReenvioDeConviteExpiradoAtualizaORegistroExistente(): void
    {
        $email     = 'reenvio-expirado@ifro.edu.br';
        $tokenHash = hash('sha256', 'token-expirado');
        $conviteId = (int) $this->conviteModel->insert([
            'emissor_id'    => $this->operadorId,
            'email'          => $email,
            'email_pendente' => null,
            'token_hash'      => $tokenHash,
            'status'         => 'expirado',
            'expira_em'      => date('Y-m-d H:i:s', time() - 60),
        ], true);
        $mensagem = '';
        $this->configurarEmail(true, $mensagem);
        $antes = time();

        $resultado = (new ConviteService())->reenviarConvite($conviteId);
        $convites  = $this->conviteModel->where('email', $email)->findAll();

        $this->assertTrue($resultado['sucesso']);
        $this->assertSame($conviteId, $resultado['convite_id']);
        $this->assertCount(1, $convites);
        $this->assertSame($conviteId, (int) $convites[0]['id']);
        $this->assertSame('pendente', $convites[0]['status']);
        $this->assertSame($email, $convites[0]['email_pendente']);
        $this->assertNotSame($tokenHash, $convites[0]['token_hash']);
        $this->assertNotNull($convites[0]['ultimo_reenvio_em']);
        $this->assertEqualsWithDelta(
            strtotime($convites[0]['ultimo_reenvio_em']) + 1800,
            strtotime($convites[0]['expira_em']),
            1
        );
        $this->assertGreaterThanOrEqual($antes + 1800, strtotime($convites[0]['expira_em']) + 1);
    }

    public function testReenvioDeConvitePendenteRenovaOLinkSemDuplicar(): void
    {
        $email     = 'reenvio-pendente@ifro.edu.br';
        $tokenHash = hash('sha256', 'token-pendente-reenvio');
        $conviteId = (int) $this->conviteModel->insert([
            'emissor_id'    => $this->operadorId,
            'email'          => $email,
            'email_pendente' => $email,
            'token_hash'      => $tokenHash,
            'status'         => 'pendente',
            'expira_em'      => date('Y-m-d H:i:s', time() + 1800),
        ], true);
        $mensagem = '';
        $this->configurarEmail(true, $mensagem);

        $resultado = (new ConviteService())->reenviarConvite($conviteId);
        $convites  = $this->conviteModel->where('email', $email)->findAll();

        $this->assertTrue($resultado['sucesso']);
        $this->assertCount(1, $convites);
        $this->assertSame('pendente', $convites[0]['status']);
        $this->assertNotSame($tokenHash, $convites[0]['token_hash']);
    }

    public function testReenvioDePendenteVencidoAtualizaORegistroExistente(): void
    {
        $email     = 'pendente-vencido-reenvio@ifro.edu.br';
        $conviteId = (int) $this->conviteModel->insert([
            'emissor_id'    => $this->operadorId,
            'email'          => $email,
            'email_pendente' => $email,
            'token_hash'      => hash('sha256', 'token-pendente-vencido'),
            'status'         => 'pendente',
            'expira_em'      => date('Y-m-d H:i:s', time() - 60),
        ], true);
        $mensagem = '';
        $this->configurarEmail(true, $mensagem);

        $resultado = (new ConviteService())->reenviarConvite($conviteId);
        $convites  = $this->conviteModel->where('email', $email)->findAll();

        $this->assertTrue($resultado['sucesso']);
        $this->assertCount(1, $convites);
        $this->assertSame('pendente', $convites[0]['status']);
        $this->assertSame($email, $convites[0]['email_pendente']);
        $this->assertGreaterThan(time(), strtotime($convites[0]['expira_em']));
    }

    public function testReenvioRecusaQuandoEmailJaPossuiConta(): void
    {
        $email     = 'ja-cadastrado@ifro.edu.br';
        $usuarios  = model(UserModel::class);
        $usuarios->save(new User([
            'username' => 'ja.cadastrado',
            'email'    => $email,
            'password' => 'SenhaSegura#987654',
            'active'   => true,
        ]));
        $conviteId = $this->inserirConviteFixture($email, 'expirado', 'hash-ja-cadastrado');
        $mensagem  = '';
        $envios    = 0;
        $this->configurarEmail(true, $mensagem, static function () use (&$envios): void {
            $envios++;
        });

        $resultado = (new ConviteService())->reenviarConvite($conviteId);
        $convite   = $this->conviteModel->find($conviteId);

        $this->assertFalse($resultado['sucesso']);
        $this->assertSame('CONVITE_CONTA_EXISTENTE', $resultado['codigo']);
        $this->assertSame('regra_negocio', $resultado['tipo']);
        $this->assertSame('expirado', $convite['status']);
        $this->assertSame(0, $envios);
    }

    public function testListarExibeConvitePendenteVencidoComoExpirado(): void
    {
        $this->conviteModel->insert([
            'emissor_id'     => $this->operadorId,
            'email'          => 'vencido@ifro.edu.br',
            'email_pendente' => 'vencido@ifro.edu.br',
            'token_hash'     => hash('sha256', 'hash-vencido'),
            'status'         => 'pendente',
            'expira_em'      => date('Y-m-d H:i:s', time() - 60),
        ]);
        $this->inserirConviteFixture('valido@ifro.edu.br', 'pendente', 'hash-valido');
        $servico = new ConviteService();

        $todos     = $servico->listarConvites();
        $pendentes = $servico->listarConvites(0, 10, '', 'pendente');
        $expirados = $servico->listarConvites(0, 10, '', 'expirado');
        $situacoes = array_column($todos['convites'], 'status', 'email');

        $this->assertSame('expirado', $situacoes['vencido@ifro.edu.br']);
        $this->assertSame('pendente', $situacoes['valido@ifro.edu.br']);
        $this->assertSame(['valido@ifro.edu.br'], array_column($pendentes['convites'], 'email'));
        $this->assertSame(['vencido@ifro.edu.br'], array_column($expirados['convites'], 'email'));
        $this->assertSame(1, $servico->contarPendentes());
    }

    public function testListarUsaDataDoUltimoReenvioComoEmissao(): void
    {
        $reenvioEm = date('Y-m-d H:i:s', time() - 120);
        $this->conviteModel->insert([
            'emissor_id'        => $this->operadorId,
            'email'             => 'emissao-reenvio@ifro.edu.br',
            'email_pendente'    => 'emissao-reenvio@ifro.edu.br',
            'token_hash'        => hash('sha256', 'hash-emissao-reenvio'),
            'status'            => 'pendente',
            'expira_em'         => date('Y-m-d H:i:s', time() + 1680),
            'total_reenvios'    => 1,
            'ultimo_reenvio_em' => $reenvioEm,
        ]);

        $resultado = (new ConviteService())->listarConvites();

        $this->assertSame($reenvioEm, $resultado['convites'][0]['emitido_em']);
    }

    public function testListarOrdenaPelaDataDeEmissaoMaisRecente(): void
    {
        $reenviadoId = $this->conviteModel->insert([
            'emissor_id'        => $this->operadorId,
            'email'             => 'reenviado-agora@ifro.edu.br',
            'email_pendente'    => 'reenviado-agora@ifro.edu.br',
            'token_hash'        => hash('sha256', 'hash-reenviado-agora'),
            'status'            => 'pendente',
            'expira_em'         => date('Y-m-d H:i:s', time() + 1740),
            'total_reenvios'    => 1,
            'ultimo_reenvio_em' => date('Y-m-d H:i:s', time() - 60),
        ]);
        $semReenvioId = $this->conviteModel->insert([
            'emissor_id'     => $this->operadorId,
            'email'          => 'sem-reenvio@ifro.edu.br',
            'email_pendente' => 'sem-reenvio@ifro.edu.br',
            'token_hash'     => hash('sha256', 'hash-sem-reenvio'),
            'status'         => 'pendente',
            'expira_em'      => date('Y-m-d H:i:s', time() + 1200),
        ]);
        // O convite reenviado foi criado antes, mas o reenvio é a emissão mais recente.
        $this->db->table('convites')->where('id', $reenviadoId)
            ->update(['created_at' => date('Y-m-d H:i:s', time() - 3600)]);
        $this->db->table('convites')->where('id', $semReenvioId)
            ->update(['created_at' => date('Y-m-d H:i:s', time() - 600)]);

        $convites = (new ConviteService())->listarConvites()['convites'];

        $this->assertSame([$reenviadoId, $semReenvioId], array_column($convites, 'id'));
    }

    public function testListarMantemReenvioDisponivelDuranteIntervaloComTempoRestante(): void
    {
        $this->conviteModel->insert([
            'emissor_id'        => $this->operadorId,
            'email'             => 'em-intervalo@ifro.edu.br',
            'email_pendente'    => 'em-intervalo@ifro.edu.br',
            'token_hash'        => hash('sha256', 'hash-em-intervalo'),
            'status'            => 'pendente',
            'expira_em'         => date('Y-m-d H:i:s', time() + 1680),
            'total_reenvios'    => 1,
            'ultimo_reenvio_em' => date('Y-m-d H:i:s', time() - 120),
        ]);

        $convite = (new ConviteService())->listarConvites()['convites'][0];

        $this->assertTrue($convite['pode_reenviar']);
        $this->assertTrue($convite['em_intervalo']);
        $this->assertEqualsWithDelta(180, $convite['segundos_restantes'], 2);
    }

    public function testListarOcultaReenvioQuandoLimiteAtingido(): void
    {
        $this->conviteModel->insert([
            'emissor_id'     => $this->operadorId,
            'email'          => 'limite-listagem@ifro.edu.br',
            'email_pendente' => null,
            'token_hash'     => hash('sha256', 'hash-limite-listagem'),
            'status'         => 'expirado',
            'expira_em'      => date('Y-m-d H:i:s', time() - 60),
            'total_reenvios' => 3,
        ]);

        $convite = (new ConviteService())->listarConvites()['convites'][0];

        $this->assertFalse($convite['pode_reenviar']);
        $this->assertFalse($convite['em_intervalo']);
        $this->assertSame(0, $convite['segundos_restantes']);
    }

    public function testRenovacaoRecusaDadosInvalidosSemAfetarConsultasSeguintes(): void
    {
        $conviteId = $this->inserirConviteFixture('renovacao-invalida@ifro.edu.br', 'expirado', 'hash-renovacao');

        $renovado = $this->conviteModel->renovarParaReenvio($conviteId, [
            'token_hash' => 'hash-invalido',
            'status'     => 'pendente',
            'expira_em'  => date('Y-m-d H:i:s', time() + 1800),
        ]);

        $this->assertFalse($renovado);
        $this->assertArrayHasKey('token_hash', $this->conviteModel->errors());
        $this->assertSame('expirado', $this->conviteModel->find($conviteId)['status']);
        $this->assertSame(1, $this->conviteModel->countAllResults());
    }

    public function testRenovacaoNaoAlteraConviteConsumido(): void
    {
        $conviteId = $this->inserirConviteFixture('renovacao-consumido@ifro.edu.br', 'consumido', 'hash-consumido');

        $renovado = $this->conviteModel->renovarParaReenvio($conviteId, [
            'token_hash' => hash('sha256', 'novo-token'),
            'status'     => 'pendente',
            'expira_em'  => date('Y-m-d H:i:s', time() + 1800),
        ]);

        $this->assertFalse($renovado);
        $this->assertSame('consumido', $this->conviteModel->find($conviteId)['status']);
    }

    public function testAplicacaoUsaFusoHorarioDePortoVelho(): void
    {
        $this->assertSame('America/Porto_Velho', config(\Config\App::class)->appTimezone);
        $this->assertSame('America/Porto_Velho', date_default_timezone_get());
        $this->assertSame('-04:00', date('P'));
    }

    public function testReenvioRegistraAuditoriaComoReenvio(): void
    {
        $email = 'auditoria-reenvio@ifro.edu.br';
        $conviteId = (int) $this->conviteModel->insert([
            'emissor_id'    => $this->operadorId,
            'email'          => $email,
            'email_pendente' => null,
            'token_hash'      => hash('sha256', 'token-auditoria-reenvio'),
            'status'         => 'expirado',
            'expira_em'      => date('Y-m-d H:i:s', time() - 60),
        ], true);
        $mensagem = '';
        $this->configurarEmail(true, $mensagem);

        (new ConviteService())->reenviarConvite($conviteId);
        $evento = model(EventoAuditoriaModel::class)->where('acao', 'reenviar_convite')->first();

        $this->assertNotNull($evento);
        $this->assertSame('concluida', $evento['resultado']);
        $this->assertSame($this->operadorId, (int) $evento['usuario_id']);
        $this->assertStringNotContainsString($email, $evento['descricao']);
        $this->assertStringContainsString('situação alterada de expirado para pendente', $evento['descricao']);
        $this->assertStringContainsString('reenvio 1 de 3', $evento['descricao']);
    }

    public function testAuditoriaDoReenvioDescrevePendenteComPrazoVencido(): void
    {
        $conviteId = (int) $this->conviteModel->insert([
            'emissor_id'     => $this->operadorId,
            'email'          => 'auditoria-vencido@ifro.edu.br',
            'email_pendente' => 'auditoria-vencido@ifro.edu.br',
            'token_hash'     => hash('sha256', 'token-auditoria-vencido'),
            'status'         => 'pendente',
            'expira_em'      => date('Y-m-d H:i:s', time() - 60),
            'total_reenvios' => 1,
        ], true);
        $mensagem = '';
        $this->configurarEmail(true, $mensagem);

        (new ConviteService())->reenviarConvite($conviteId);
        $evento = model(EventoAuditoriaModel::class)->where('acao', 'reenviar_convite')->first();

        $this->assertStringContainsString('de pendente com prazo vencido para pendente', $evento['descricao']);
        $this->assertStringContainsString('reenvio 2 de 3', $evento['descricao']);
    }

    public function testFalhaNaAuditoriaDoReenvioMantemConviteAnterior(): void
    {
        $email     = 'reenvio-auditoria-falhou@ifro.edu.br';
        $tokenHash = hash('sha256', 'token-reenvio-auditoria');
        $conviteId = (int) $this->conviteModel->insert([
            'emissor_id'     => $this->operadorId,
            'email'          => $email,
            'email_pendente' => null,
            'token_hash'     => $tokenHash,
            'status'         => 'expirado',
            'expira_em'      => date('Y-m-d H:i:s', time() - 60),
            'total_reenvios' => 1,
        ], true);
        $mensagem = '';
        $envios   = 0;
        $this->configurarEmail(true, $mensagem, static function () use (&$envios): void {
            $envios++;
        });
        $auditoria = $this->createMock(AuditoriaService::class);
        $auditoria->expects($this->once())
            ->method('registrar')
            ->willThrowException(new RuntimeException('Falha simulada na auditoria.'));

        $resultado = (new ConviteService($auditoria))->reenviarConvite($conviteId);
        $convite   = $this->conviteModel->find($conviteId);

        $this->assertFalse($resultado['sucesso']);
        $this->assertSame('CONVITE_PREPARO_FALHOU', $resultado['codigo']);
        $this->assertSame('expirado', $convite['status']);
        $this->assertNull($convite['email_pendente']);
        $this->assertSame($tokenHash, $convite['token_hash']);
        $this->assertSame(1, (int) $convite['total_reenvios']);
        $this->assertNull($convite['ultimo_reenvio_em']);
        $this->assertSame(1, $this->conviteModel->where('email', $email)->countAllResults());
        $this->assertSame(0, model(EventoAuditoriaModel::class)->countAllResults());
        $this->assertSame(0, $envios);
    }

    public function testUnicidadeNoBancoImpedeConvitesPendentesSimultaneos(): void
    {
        $dados = [
            'emissor_id'    => $this->operadorId,
            'email'          => 'concorrente@ifro.edu.br',
            'email_pendente' => 'concorrente@ifro.edu.br',
            'token_hash'      => hash('sha256', 'primeiro'),
            'status'         => 'pendente',
            'expira_em'      => date('Y-m-d H:i:s', time() + 1800),
        ];

        $this->assertNotFalse($this->conviteModel->insert($dados));
        $dados['token_hash'] = hash('sha256', 'segundo');
        $this->expectException(DatabaseException::class);

        $this->conviteModel->insert($dados);
    }

    public function testListarRetornaTodosConvites(): void
    {
        $this->inserirConviteFixture('lista1@ifro.edu.br', 'pendente', 'hash-lista1');
        $this->inserirConviteFixture('lista2@ifro.edu.br', 'expirado', 'hash-lista2');

        $resultado = (new ConviteService())->listarConvites();

        $this->assertSame(2, $resultado['total']);
        $this->assertSame(2, $resultado['filtrados']);
        $this->assertCount(2, $resultado['convites']);
    }

    public function testListarFiltrarPorStatus(): void
    {
        $this->inserirConviteFixture('filtro-pendente@ifro.edu.br', 'pendente', 'hash-fp');
        $this->inserirConviteFixture('filtro-consumido@ifro.edu.br', 'consumido', 'hash-fc');

        $resultado = (new ConviteService())->listarConvites(0, 10, '', 'pendente');

        // O total ignora o filtro (recordsTotal); só os filtrados respeitam a situação (recordsFiltered).
        $this->assertSame(2, $resultado['total']);
        $this->assertSame(1, $resultado['filtrados']);
        $this->assertCount(1, $resultado['convites']);
        $this->assertSame('filtro-pendente@ifro.edu.br', $resultado['convites'][0]['email']);
    }

    public function testListarPesquisarPorEmail(): void
    {
        $this->inserirConviteFixture('busca-match@ifro.edu.br', 'pendente', 'hash-bm');
        $this->inserirConviteFixture('outro@ifro.edu.br', 'expirado', 'hash-outro');

        $resultado = (new ConviteService())->listarConvites(0, 10, 'busca-match', '');

        $this->assertSame(2, $resultado['total']);
        $this->assertSame(1, $resultado['filtrados']);
        $this->assertSame('busca-match@ifro.edu.br', $resultado['convites'][0]['email']);
    }

    public function testListarMarcaPodeReenviarFalsoParaUsuarioSemPermissaoCriarContas(): void
    {
        $this->inserirConviteFixture('sem-perm-listar@ifro.edu.br', 'pendente', 'hash-spl');
        $usuarioId = $this->criarUsuario('user');
        auth()->logout();
        auth()->login(auth()->getProvider()->findById($usuarioId));

        $resultado = (new ConviteService())->listarConvites();

        $this->assertFalse($resultado['convites'][0]['pode_reenviar']);
    }

    public function testReenvioDeConvitePendenteMantemEstadoAnteriorEmFalhaDaRenovacao(): void
    {
        $email     = 'rollback-pend@ifro.edu.br';
        $conviteId = $this->inserirConviteFixture($email, 'pendente', 'hash-rollback');

        $convitesFalhando = new class ($this->db) extends ConviteModel {
            public function renovarParaReenvio(int $conviteId, array $dados): bool
            {
                return false;
            }
        };
        Factories::injectMock('models', ConviteModel::class, $convitesFalhando);

        $resultado = (new ConviteService())->reenviarConvite($conviteId);

        Factories::reset('models');
        $convite = model(ConviteModel::class)->find($conviteId);

        $this->assertFalse($resultado['sucesso']);
        $this->assertSame('pendente', $convite['status']);
        $this->assertSame($email, $convite['email_pendente']);
        $this->assertSame(hash('sha256', 'hash-rollback'), $convite['token_hash']);
        $this->assertSame(1, model(ConviteModel::class)->countAllResults());
        $this->assertSame(0, model(EventoAuditoriaModel::class)->countAllResults());
    }

    public function testReenvioRecusaQuandoLimiteDeReenviosAtingido(): void
    {
        $conviteId = (int) $this->conviteModel->insert([
            'emissor_id'     => $this->operadorId,
            'email'          => 'limite@ifro.edu.br',
            'email_pendente' => null,
            'token_hash'     => hash('sha256', 'token-limite'),
            'status'         => 'expirado',
            'expira_em'      => date('Y-m-d H:i:s', time() - 60),
            'total_reenvios' => 3,
        ], true);

        $resultado = (new ConviteService())->reenviarConvite($conviteId);

        $this->assertFalse($resultado['sucesso']);
        $this->assertSame('CONVITE_LIMITE_REENVIOS', $resultado['codigo']);
        $this->assertSame('regra_negocio', $resultado['tipo']);
    }

    public function testReenvioRecusaQuandoDentroDoIntervaloMinimo(): void
    {
        $conviteId = (int) $this->conviteModel->insert([
            'emissor_id'        => $this->operadorId,
            'email'             => 'intervalo@ifro.edu.br',
            'email_pendente'    => null,
            'token_hash'        => hash('sha256', 'token-intervalo'),
            'status'            => 'expirado',
            'expira_em'         => date('Y-m-d H:i:s', time() - 60),
            'total_reenvios'    => 1,
            'ultimo_reenvio_em' => date('Y-m-d H:i:s', time() - 2 * 60),
        ], true);

        $resultado = (new ConviteService())->reenviarConvite($conviteId);

        $this->assertFalse($resultado['sucesso']);
        $this->assertSame('CONVITE_INTERVALO', $resultado['codigo']);
        $this->assertSame('regra_negocio', $resultado['tipo']);
        $this->assertSame(
            'Este convite foi reenviado recentemente. Aguarde 3 minutos para reenviar novamente.',
            $resultado['mensagem']
        );
    }

    public function testReenvioPermitidoAposIntervaloMinimo(): void
    {
        $conviteId = (int) $this->conviteModel->insert([
            'emissor_id'        => $this->operadorId,
            'email'             => 'apos-intervalo@ifro.edu.br',
            'email_pendente'    => null,
            'token_hash'        => hash('sha256', 'token-apos-intervalo'),
            'status'            => 'expirado',
            'expira_em'         => date('Y-m-d H:i:s', time() - 60),
            'total_reenvios'    => 1,
            'ultimo_reenvio_em' => date('Y-m-d H:i:s', time() - 6 * 60),
        ], true);
        $mensagem = '';
        $this->configurarEmail(true, $mensagem);

        $resultado = (new ConviteService())->reenviarConvite($conviteId);

        $this->assertTrue($resultado['sucesso']);
        $this->assertSame('CONVITE_ENVIO_ACEITO', $resultado['codigo']);
    }

    public function testReenvioRecusaGrupoRemovidoDaConfiguracao(): void
    {
        $conviteId = (int) $this->conviteModel->insert([
            'emissor_id'     => $this->operadorId,
            'email'          => 'grupo-removido@ifro.edu.br',
            'email_pendente' => null,
            'token_hash'     => hash('sha256', 'token-grupo-removido'),
            'status'         => 'expirado',
            'expira_em'      => date('Y-m-d H:i:s', time() - 60),
            'grupos'         => json_encode(['grupo-inexistente'], JSON_THROW_ON_ERROR),
        ], true);

        $resultado = (new ConviteService())->reenviarConvite($conviteId);

        $this->assertFalse($resultado['sucesso']);
        $this->assertSame('CONVITE_GRUPO_INVALIDO', $resultado['codigo']);
    }

    public function testReenvioRecusaGrupoNaoConcedivelPeloOperador(): void
    {
        $conviteId = (int) $this->conviteModel->insert([
            'emissor_id'     => $this->operadorId,
            'email'          => 'grupo-restrito@ifro.edu.br',
            'email_pendente' => null,
            'token_hash'     => hash('sha256', 'token-grupo-restrito'),
            'status'         => 'expirado',
            'expira_em'      => date('Y-m-d H:i:s', time() - 60),
            'grupos'         => json_encode(['superadmin'], JSON_THROW_ON_ERROR),
        ], true);

        $resultado = (new ConviteService())->reenviarConvite($conviteId);

        // operadorId tem grupo 'admin' (contas.criar mas não acessos.administrar)
        $this->assertFalse($resultado['sucesso']);
        $this->assertSame('CONVITE_GRUPOS_SEM_PERMISSAO', $resultado['codigo']);
        $this->assertSame('permissao', $resultado['tipo']);
    }

    public function testReenvioIncrementaContadorNoMesmoConvite(): void
    {
        $email     = 'contador@ifro.edu.br';
        $conviteId = (int) $this->conviteModel->insert([
            'emissor_id'        => $this->operadorId,
            'email'             => $email,
            'email_pendente'    => null,
            'token_hash'        => hash('sha256', 'token-contador'),
            'status'            => 'expirado',
            'expira_em'         => date('Y-m-d H:i:s', time() - 60),
            'total_reenvios'    => 1,
            'ultimo_reenvio_em' => date('Y-m-d H:i:s', time() - 6 * 60),
        ], true);
        $mensagem = '';
        $this->configurarEmail(true, $mensagem);

        (new ConviteService())->reenviarConvite($conviteId);
        $convite = $this->conviteModel->find($conviteId);

        $this->assertSame('pendente', $convite['status']);
        $this->assertSame(2, (int) $convite['total_reenvios']);
        $this->assertNotNull($convite['ultimo_reenvio_em']);
        $this->assertSame(1, $this->conviteModel->where('email', $email)->countAllResults());
    }

    private function inserirConviteFixture(string $email, string $status, string $tokenSeed): int
    {
        $ativo = $status === 'pendente';

        return (int) $this->conviteModel->insert([
            'emissor_id'    => $this->operadorId,
            'email'          => $email,
            'email_pendente' => $ativo ? $email : null,
            'token_hash'     => hash('sha256', $tokenSeed),
            'status'         => $status,
            'expira_em'      => date('Y-m-d H:i:s', $ativo ? time() + 1800 : time() - 60),
        ], true);
    }

    public function testConclusaoPersisteContaIdentidadeGruposConsumoEAuditoriaUmaVez(): void
    {
        $token = 'convite-valido-' . bin2hex(random_bytes(16));
        $conviteId = $this->conviteModel->insert([
            'emissor_id' => $this->operadorId,
            'email' => 'novo.usuario@ifro.edu.br',
            'email_pendente' => 'novo.usuario@ifro.edu.br',
            'token_hash' => hash('sha256', $token),
            'status' => 'pendente',
            'expira_em' => date('Y-m-d H:i:s', time() + 3600),
            'grupos' => json_encode(['user', 'beta'], JSON_THROW_ON_ERROR),
        ]);
        auth()->logout();

        $servico = new ConviteService();
        $this->assertTrue($servico->validarConvite($token)['sucesso']);
        $dados = [
            'token' => $token,
            'nome_completo' => 'Pessoa de Teste',
            'password' => 'SenhaSegura#987654',
            'password_confirm' => 'SenhaSegura#987654',
        ];
        $resultado = $servico->concluirCadastro($dados);
        $this->assertSame('CADASTRO_CONCLUIDO', $resultado['codigo']);

        $usuario = auth()->getProvider()->findByCredentials(['email' => 'novo.usuario@ifro.edu.br']);
        $this->assertNotNull($usuario);
        $this->assertNull($usuario->username);
        $this->assertSame('Pessoa de Teste', $usuario->nome_completo);
        $this->assertTrue($usuario->inGroup('user'));
        $this->assertTrue($usuario->inGroup('beta'));
        $this->assertTrue(password_verify($dados['password'], (string) $usuario->getPasswordHash()));
        $this->assertSame('consumido', $this->conviteModel->find($conviteId)['status']);
        $eventos = $this->db->table('eventos_auditoria')->where('acao', 'concluir_cadastro');
        $this->assertSame(1, $eventos->countAllResults());

        $this->assertFalse($servico->validarConvite($token)['sucesso']);
        $this->assertSame('CONVITE_INDISPONIVEL', $servico->concluirCadastro($dados)['codigo']);
        $this->assertSame(1, $eventos->where('acao', 'concluir_cadastro')->countAllResults());
    }

    public function testFluxoCompletoDeEmissaoExpiracaoReenvioEConclusao(): void
    {
        $email    = 'fluxo-completo@ifro.edu.br';
        $mensagem = '';
        $this->configurarEmail(true, $mensagem);
        $servico = new ConviteService();

        // Emissão: o convite nasce pendente e com validade de 30 minutos.
        $emissao     = $servico->emitirConvite($email);
        $tokenAntigo = $this->extrairToken($mensagem);
        $conviteId   = (int) $this->conviteModel->where('email', $email)->first()['id'];
        $this->assertTrue($emissao['sucesso']);
        $this->assertSame('pendente', $servico->listarConvites()['convites'][0]['status']);

        // Expiração: vencido o prazo, a listagem e o link tratam o convite como expirado.
        $this->db->table('convites')->where('id', $conviteId)
            ->update(['expira_em' => date('Y-m-d H:i:s', time() - 60)]);
        $this->assertSame('expirado', $servico->listarConvites()['convites'][0]['status']);
        $this->assertSame('CONVITE_EXPIRADO', $servico->validarConvite($tokenAntigo)['codigo']);

        // Reenvio: mesmo registro, de volta a pendente, com novo link; o link antigo deixa de valer.
        $reenvio    = $servico->reenviarConvite($conviteId);
        $tokenNovo  = $this->extrairToken($mensagem);
        $listagem   = $servico->listarConvites();
        $this->assertTrue($reenvio['sucesso']);
        $this->assertSame(1, $listagem['total']);
        $this->assertSame('pendente', $listagem['convites'][0]['status']);
        $this->assertNotSame($tokenAntigo, $tokenNovo);
        $this->assertFalse($servico->validarConvite($tokenAntigo)['sucesso']);
        $this->assertTrue($servico->validarConvite($tokenNovo)['sucesso']);

        // Conclusão com o novo link.
        auth()->logout();
        $conclusao = $servico->concluirCadastro([
            'token'            => $tokenNovo,
            'nome_completo'    => 'Pessoa de Teste',
            'password'         => 'SenhaSegura#987654',
            'password_confirm' => 'SenhaSegura#987654',
        ]);
        $this->assertSame('CADASTRO_CONCLUIDO', $conclusao['codigo']);
        $this->assertSame('consumido', $this->conviteModel->find($conviteId)['status']);

        // Depois do cadastro concluído, o convite não pode mais ser reenviado.
        auth()->login(auth()->getProvider()->findById($this->operadorId));
        $this->assertSame('CONVITE_NAO_REENVIVEL', $servico->reenviarConvite($conviteId)['codigo']);
        $this->assertSame(1, $this->conviteModel->where('email', $email)->countAllResults());
    }

    #[DataProvider('provedoresDeEmail')]
    public function testEmiteEConcluiCadastroComEmailDeQualquerProvedor(string $email): void
    {
        $mensagem = '';
        $this->configurarEmail(true, $mensagem);
        $servico = new ConviteService();

        $emissao = $servico->emitirConvite($email);
        preg_match('/href="[^"]*token=([^"&]+)"/', html_entity_decode($mensagem, ENT_QUOTES, 'UTF-8'), $partes);
        $token = rawurldecode($partes[1] ?? '');
        auth()->logout();

        $this->assertTrue($emissao['sucesso']);
        $this->assertNotSame('', $token);
        $this->assertTrue($servico->validarConvite($token)['sucesso']);

        $dados = [
            'token' => $token,
            'nome_completo' => 'Pessoa de Teste',
            'password' => 'SenhaSegura#987654',
            'password_confirm' => 'SenhaSegura#987654',
        ];
        $resultado = $servico->concluirCadastro($dados);
        $usuario = auth()->getProvider()->findByCredentials(['email' => $email]);

        $this->assertSame('CADASTRO_CONCLUIDO', $resultado['codigo']);
        $this->assertNotNull($usuario);
        $this->assertTrue($usuario->inGroup('user'));
        $this->assertTrue(password_verify($dados['password'], (string) $usuario->getPasswordHash()));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function provedoresDeEmail(): array
    {
        return [
            'Gmail' => ['pessoa.externa@gmail.com'],
            'Outlook' => ['pessoa.externa@outlook.com'],
            'domínio institucional' => ['pessoa.interna@ifro.edu.br'],
        ];
    }

    public function testConclusaoRecusaConviteExpiradoSemCriarConta(): void
    {
        $token = 'convite-expirado-' . bin2hex(random_bytes(16));
        $this->conviteModel->insert([
            'emissor_id' => $this->operadorId,
            'email' => 'expirado@ifro.edu.br',
            'email_pendente' => 'expirado@ifro.edu.br',
            'token_hash' => hash('sha256', $token),
            'status' => 'pendente',
            'expira_em' => date('Y-m-d H:i:s', time() - 60),
        ]);
        auth()->logout();
        $resultado = (new ConviteService())->concluirCadastro([
            'token' => $token,
            'nome_completo' => 'Pessoa de Teste',
            'password' => 'SenhaSegura#987654',
            'password_confirm' => 'SenhaSegura#987654',
        ]);

        $this->assertSame('CONVITE_INDISPONIVEL', $resultado['codigo']);
        $this->assertNull(auth()->getProvider()->findByCredentials(['email' => 'expirado@ifro.edu.br']));
        $eventos = $this->db->table('eventos_auditoria')->where('acao', 'concluir_cadastro');
        $this->assertSame(0, $eventos->countAllResults());
    }

    public function testValidacaoRecusaEstadoConsumido(): void
    {
        auth()->logout();
        $servico = new ConviteService();
        $token = 'convite-consumido-' . bin2hex(random_bytes(12));
        $this->assertNotFalse($this->conviteModel->insert([
            'emissor_id' => $this->operadorId,
            'email' => 'consumido@ifro.edu.br',
            'token_hash' => hash('sha256', $token),
            'status' => 'consumido',
            'expira_em' => date('Y-m-d H:i:s', time() + 3600),
        ]));

        $this->assertFalse($servico->validarConvite($token)['sucesso']);
    }

    public function testFalhaNaAuditoriaReverteContaIdentidadeGruposEConsumo(): void
    {
        $token = 'convite-auditoria-' . bin2hex(random_bytes(16));
        $conviteId = $this->conviteModel->insert([
            'emissor_id' => $this->operadorId,
            'email' => 'auditoria.falhou@ifro.edu.br',
            'email_pendente' => 'auditoria.falhou@ifro.edu.br',
            'token_hash' => hash('sha256', $token),
            'status' => 'pendente',
            'expira_em' => date('Y-m-d H:i:s', time() + 3600),
            'grupos' => json_encode(['user'], JSON_THROW_ON_ERROR),
        ]);
        $auditoria = $this->createMock(AuditoriaService::class);
        $auditoria->method('registrar')->willThrowException(new RuntimeException('Falha simulada'));
        auth()->logout();

        $resultado = (new ConviteService($auditoria))->concluirCadastro([
            'token' => $token,
            'nome_completo' => 'Pessoa de Teste',
            'password' => 'SenhaSegura#987654',
            'password_confirm' => 'SenhaSegura#987654',
        ]);

        $this->assertSame('CADASTRO_FALHOU', $resultado['codigo']);
        $this->assertSame('pendente', $this->conviteModel->find($conviteId)['status']);
        $this->assertNull(auth()->getProvider()->findByCredentials(['email' => 'auditoria.falhou@ifro.edu.br']));
        $eventos = $this->db->table('eventos_auditoria')->where('acao', 'concluir_cadastro');
        $this->assertSame(0, $eventos->countAllResults());
    }

    public function testGruposCorrompidosImpedemCadastroSemConsumirConvite(): void
    {
        auth()->logout();
        foreach (['invalido', '[]', '[123]', '[["user"]]', '["inexistente"]'] as $indice => $grupos) {
            $token = 'token-corrompido-' . $indice;
            $id = $this->conviteModel->insert([
                'emissor_id' => $this->operadorId,
                'email' => 'corrompido' . $indice . '@ifro.edu.br',
                'token_hash' => hash('sha256', $token),
                'status' => 'pendente',
                'expira_em' => date('Y-m-d H:i:s', time() + 3600),
                'grupos' => $grupos,
            ]);
            $servico = new ConviteService();
            $this->assertFalse($servico->validarConvite($token)['sucesso']);
            $this->assertFalse($servico->concluirCadastro([
                'token' => $token,
                'nome_completo' => 'Pessoa de Teste',
                'password' => 'SenhaSegura#987654',
                'password_confirm' => 'SenhaSegura#987654',
            ])['sucesso']);
            $this->assertSame('pendente', $this->conviteModel->find($id)['status']);
        }
    }

    private function extrairToken(string $mensagem): string
    {
        preg_match('/href="[^"]*token=([^"&]+)"/', html_entity_decode($mensagem, ENT_QUOTES, 'UTF-8'), $partes);

        return rawurldecode($partes[1] ?? '');
    }

    private function configurarEmail(
        bool $aceito,
        string &$mensagem,
        ?Closure $aoEnviar = null,
        ?Closure $aoConfigurarRemetente = null
    ): void {
        $email = $this->createMock(Email::class);
        $email->method('clear')->willReturnSelf();
        $email->method('setMailType')->willReturnSelf();
        $email->method('setFrom')->willReturnCallback(
            static function (string $remetente, string $nome) use ($email, $aoConfigurarRemetente): Email {
                $aoConfigurarRemetente?->__invoke($remetente, $nome);

                return $email;
            }
        );
        $email->method('setTo')->willReturnSelf();
        $email->method('setSubject')->willReturnSelf();
        $email->method('setMessage')->willReturnCallback(
            static function (string $conteudo) use (&$mensagem, $email): Email {
                $mensagem = $conteudo;

                return $email;
            }
        );
        $email->method('setAltMessage')->willReturnCallback(
            static function (string $conteudo) use (&$mensagem, $email): Email {
                $mensagem .= "\n" . $conteudo;

                return $email;
            }
        );
        $email->method('send')->willReturnCallback(static function () use ($aceito, $aoEnviar): bool {
            $aoEnviar?->__invoke();

            return $aceito;
        });

        BaseService::injectMock('email', $email);
    }

    private function criarUsuario(string $grupo): int
    {
        $usuarios = model(UserModel::class);
        $usuarios->save(new User(['username' => 'usuario.' . bin2hex(random_bytes(8)), 'active' => true]));
        $usuarioId = (int) $usuarios->getInsertID();
        $usuario   = $usuarios->findById($usuarioId);
        $usuario->addGroup($grupo);

        return $usuarioId;
    }
}
