<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\AcessoService;
use CodeIgniter\Test\CIUnitTestCase;

final class AcessoServiceTest extends CIUnitTestCase
{
    private const HIERARQUIA = ['user', 'developer', 'admin', 'superadmin'];

    public function testListaGruposAbaixoDoMaiorNivelDoOperador(): void
    {
        $acesso = new AcessoService(self::HIERARQUIA);

        $this->assertSame(
            ['user', 'developer'],
            $acesso->listarGruposAbaixoDoOperador(['user', 'admin', 'desconhecido'])
        );
    }

    public function testDistingueOperadorSemNivelDoNivelMaisBaixo(): void
    {
        $acesso = new AcessoService(self::HIERARQUIA);

        $this->assertNull($acesso->listarGruposAbaixoDoOperador([]));
        $this->assertNull($acesso->listarGruposAbaixoDoOperador(['desconhecido']));
        $this->assertSame([], $acesso->listarGruposAbaixoDoOperador(['user']));
    }

    public function testComparaOMaiorNivelDeCadaConta(): void
    {
        $acesso = new AcessoService(self::HIERARQUIA);

        $this->assertTrue($acesso->superaHierarquia(['user', 'admin'], ['developer']));
        $this->assertFalse($acesso->superaHierarquia(['admin'], ['user', 'admin']));
        $this->assertFalse($acesso->superaHierarquia(['admin'], ['user', 'superadmin']));
    }

    public function testTrataContasSemGruposEGruposDesconhecidos(): void
    {
        $acesso = new AcessoService(self::HIERARQUIA);

        $this->assertTrue($acesso->superaHierarquia(['admin'], null));
        $this->assertFalse($acesso->superaHierarquia(null, ['user']));
        $this->assertFalse($acesso->superaHierarquia(['desconhecido'], ['user']));
        $this->assertFalse($acesso->superaHierarquia(['admin', 'desconhecido'], ['superadmin']));
        $this->assertFalse($acesso->superaHierarquia(['superadmin'], ['user', 'desconhecido']));
    }
}
