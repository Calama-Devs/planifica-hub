<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Database\Migrations\CriaConfiguracaoDeGruposInativos;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\AuthGroups;
use Config\Database;

final class CriaConfiguracaoDeGruposInativosMigrationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace = null;

    private const REGISTRO = ['class' => AuthGroups::class, 'key' => 'gruposInativos'];

    public function testCriaUmaUnicaListaVaziaMesmoSeExecutadaDeNovo(): void
    {
        $this->migracao()->up();

        $this->seeNumRecords(1, 'settings', self::REGISTRO);
        $this->seeInDatabase('settings', [...self::REGISTRO, 'value' => serialize([])]);
    }

    public function testDownRemoveListaVazia(): void
    {
        $this->migracao()->down();

        $this->dontSeeInDatabase('settings', self::REGISTRO);
    }

    public function testPreservaListaPreenchida(): void
    {
        $this->db->table('settings')->where(self::REGISTRO)->update(['value' => serialize(['beta'])]);

        $this->migracao()->up();
        $this->migracao()->down();

        $this->seeNumRecords(1, 'settings', self::REGISTRO);
        $this->seeInDatabase('settings', [...self::REGISTRO, 'value' => serialize(['beta'])]);
    }

    private function migracao(): CriaConfiguracaoDeGruposInativos
    {
        return new CriaConfiguracaoDeGruposInativos(Database::forge($this->db));
    }
}
