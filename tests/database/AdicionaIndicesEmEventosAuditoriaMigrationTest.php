<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Database\Migrations\AdicionaIndicesEmEventosAuditoria;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;

final class AdicionaIndicesEmEventosAuditoriaMigrationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    private const INDICE_DATA   = 'idx_eventos_auditoria_created_at';
    private const INDICE_MODULO = 'idx_eventos_auditoria_modulo_entidade_acao';

    protected $namespace = [
        'CodeIgniter\Shield',
        'CodeIgniter\Settings',
        'App',
    ];

    public function testCriaOsIndicesDaConsultaNasColunasCertasEEmOrdem(): void
    {
        $indices = $this->indicesPorNome();

        $this->assertArrayHasKey(self::INDICE_DATA, $indices);
        $this->assertSame(['created_at'], $indices[self::INDICE_DATA]);
        $this->assertArrayHasKey(self::INDICE_MODULO, $indices);
        $this->assertSame(['modulo', 'entidade_tipo', 'acao'], $indices[self::INDICE_MODULO]);
    }

    public function testDownRemoveSomenteOsIndicesDaConsultaEUpOsRecria(): void
    {
        $outrosAntes = $this->indicesSemOsDaConsulta();
        $migration   = new AdicionaIndicesEmEventosAuditoria(Database::forge($this->db));

        $migration->down();

        $depois = $this->indicesPorNome();
        $this->assertArrayNotHasKey(self::INDICE_DATA, $depois);
        $this->assertArrayNotHasKey(self::INDICE_MODULO, $depois);
        $this->assertSame($outrosAntes, $this->indicesSemOsDaConsulta());

        $migration->up();

        $this->assertSame(['created_at'], $this->indicesPorNome()[self::INDICE_DATA]);
        $this->assertSame(['modulo', 'entidade_tipo', 'acao'], $this->indicesPorNome()[self::INDICE_MODULO]);
        $this->assertSame($outrosAntes, $this->indicesSemOsDaConsulta());
    }

    /**
     * @return array<string, list<string>> Colunas de cada índice da tabela, pelo nome do índice.
     */
    private function indicesPorNome(): array
    {
        $indices = [];

        foreach ($this->db->getIndexData('eventos_auditoria') as $nome => $indice) {
            $indices[(string) $nome] = array_values($indice->fields);
        }

        return $indices;
    }

    /**
     * @return array<string, list<string>>
     */
    private function indicesSemOsDaConsulta(): array
    {
        return array_diff_key($this->indicesPorNome(), [self::INDICE_DATA => true, self::INDICE_MODULO => true]);
    }
}
