<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\AuditoriaService;
use App\Services\ConfirmacaoAdministrativaService;
use App\Services\PermissionService;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use RuntimeException;
use Tests\Support\Traits\CriaContasTrait;

/**
 * Operações de escrita do PermissionService: confirmação, hierarquia, transação e auditoria.
 */
final class PermissionServiceTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use CriaContasTrait;

    protected $namespace = null;

    protected function setUp(): void
    {
        $this->resetServices();
        parent::setUp();
    }

    protected function tearDown(): void
    {
        auth()->logout();

        if ($this->db->tableExists('eventos_auditoria')) {
            $this->db->table('eventos_auditoria')->emptyTable();
        }

        parent::tearDown();
    }

    public function testFalhaNaAuditoriaDesfazAlteracaoDeGrupos(): void
    {
        $operador = $this->criarConta('admin.rollback', 'admin');
        $alvo = $this->criarConta('alvo.rollback', 'user', ['gerenciar.horarios']);
        auth()->login($operador);

        $auditoria = $this->createMock(AuditoriaService::class);
        $auditoria->expects(self::once())
            ->method('registrar')
            ->willThrowException(new RuntimeException('O evento de auditoria não foi gravado.'));

        $resultado = $this->criarService($operador, $auditoria)
            ->alterarGruposDoUsuario((int) $alvo->id, ['refeicoes'], 'senha-ficticia');

        self::assertFalse($resultado['sucesso']);
        self::assertSame('ERRO_INTERNO', $resultado['codigo']);

        $alvoRecarregado = $this->recarregar($alvo);
        self::assertSame(['user'], $alvoRecarregado->getGroups());
        self::assertSame(['gerenciar.horarios'], $alvoRecarregado->getPermissions());
        self::assertSame(0, $this->db->table('eventos_auditoria')->countAllResults());
    }

    public function testFalhaNaAuditoriaDesfazAlteracaoDeAvulsas(): void
    {
        $operador = $this->criarConta('admin.rollback.perm', 'admin');
        $alvo = $this->criarConta('alvo.rollback.perm', 'user');
        auth()->login($operador);

        $auditoria = $this->createMock(AuditoriaService::class);
        $auditoria->method('registrar')->willThrowException(new RuntimeException('Falha simulada.'));

        $resultado = $this->criarService($operador, $auditoria)
            ->alterarPermissoesDoUsuario((int) $alvo->id, ['gerenciar.horarios'], 'senha-ficticia');

        self::assertFalse($resultado['sucesso']);

        // A inclusão automática no grupo gerenciado também é desfeita.
        $alvoRecarregado = $this->recarregar($alvo);
        self::assertSame([], $alvoRecarregado->getPermissions());
        self::assertSame(['user'], $alvoRecarregado->getGroups());
    }

    public function testRecusaDeHierarquiaNaoGravaNemAudita(): void
    {
        $operador = $this->criarConta('admin.recusa', 'admin');
        $alvo = $this->criarConta('alvo.recusa', 'user');
        auth()->login($operador);

        $auditoria = $this->createMock(AuditoriaService::class);
        $auditoria->expects(self::never())->method('registrar');

        $resultado = $this->criarService($operador, $auditoria)
            ->alterarGruposDoUsuario((int) $alvo->id, ['admin'], 'senha-ficticia');

        self::assertFalse($resultado['sucesso']);
        self::assertSame('PERMISSAO_NEGADA', $resultado['codigo']);
        self::assertSame(['user'], $this->recarregar($alvo)->getGroups());
    }

    public function testRecusaDaConfirmacaoInterrompeAntesDeQualquerLeitura(): void
    {
        $alvo = $this->criarConta('alvo.confirmacao', 'user');
        $recusa = [
            'sucesso'  => false,
            'tipo'     => 'permissao',
            'codigo'   => 'CONFIRMACAO_INVALIDA',
            'mensagem' => 'Senha incorreta.',
        ];

        $confirmacao = $this->createMock(ConfirmacaoAdministrativaService::class);
        $confirmacao->expects(self::once())
            ->method('confirmar')
            ->with('alterar_grupos_conta', (int) $alvo->id, 'senha-ficticia')
            ->willReturn($recusa);
        $auditoria = $this->createMock(AuditoriaService::class);
        $auditoria->expects(self::never())->method('registrar');

        $resultado = (new PermissionService($confirmacao, $auditoria))
            ->alterarGruposEPermissoesDoUsuario((int) $alvo->id, ['horarios'], [], 'senha-ficticia');

        self::assertSame($recusa, $resultado);
        self::assertSame(['user'], $this->recarregar($alvo)->getGroups());
    }

    public function testEndpointCombinadoExigePermissoesAtribuir(): void
    {
        $operador = $this->criarConta('gerente.combinado', 'horarios', ['grupos.atribuir', 'gerenciar.horarios']);
        $alvo = $this->criarConta('alvo.combinado', 'user');
        auth()->login($operador);

        $resultado = $this->criarService($operador, $this->createMock(AuditoriaService::class))
            ->alterarGruposEPermissoesDoUsuario((int) $alvo->id, ['user', 'horarios'], [], 'senha-ficticia');

        self::assertSame('PERMISSAO_NEGADA', $resultado['codigo']);
        self::assertSame(['user'], $this->recarregar($alvo)->getGroups());
    }

    private function criarService(User $operador, AuditoriaService $auditoria): PermissionService
    {
        $confirmacao = $this->createMock(ConfirmacaoAdministrativaService::class);
        $confirmacao->method('confirmar')->willReturn($operador);

        return new PermissionService($confirmacao, $auditoria);
    }
}
