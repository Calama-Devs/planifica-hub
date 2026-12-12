<?php

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class AssetHelperTest extends CIUnitTestCase
{
    private const ARQUIVO_TESTE = 'assets/teste-versionamento.css';

    protected function setUp(): void
    {
        parent::setUp();
        helper('asset');
        file_put_contents(FCPATH . self::ARQUIVO_TESTE, 'body {}');
    }

    protected function tearDown(): void
    {
        if (is_file(FCPATH . self::ARQUIVO_TESTE)) {
            unlink(FCPATH . self::ARQUIVO_TESTE);
        }

        parent::tearDown();
    }

    public function testUrlUsaDataDeModificacaoComoVersao(): void
    {
        touch(FCPATH . self::ARQUIVO_TESTE, 1700000000);
        clearstatcache();

        $url = url_asset_versionado(self::ARQUIVO_TESTE);

        $this->assertSame(base_url(self::ARQUIVO_TESTE) . '?v=1700000000', $url);
    }

    public function testAlteracaoDoArquivoGeraNovaVersao(): void
    {
        touch(FCPATH . self::ARQUIVO_TESTE, 1700000000);
        clearstatcache();
        $urlAntes = url_asset_versionado(self::ARQUIVO_TESTE);

        touch(FCPATH . self::ARQUIVO_TESTE, 1700000060);
        clearstatcache();
        $urlDepois = url_asset_versionado(self::ARQUIVO_TESTE);

        $this->assertNotSame($urlAntes, $urlDepois);
        $this->assertStringEndsWith('?v=1700000060', $urlDepois);
    }

    public function testArquivoSemAlteracaoMantemMesmaVersao(): void
    {
        $primeira = url_asset_versionado(self::ARQUIVO_TESTE);
        $segunda  = url_asset_versionado(self::ARQUIVO_TESTE);

        $this->assertSame($primeira, $segunda);
    }

    public function testArquivoInexistenteUsaVersaoPadrao(): void
    {
        $url = url_asset_versionado('assets/nao-existe.css');

        $this->assertSame(base_url('assets/nao-existe.css') . '?v=1', $url);
    }

    public function testBarraInicialNoCaminhoEIgnorada(): void
    {
        $semBarra = url_asset_versionado(self::ARQUIVO_TESTE);
        $comBarra = url_asset_versionado('/' . self::ARQUIVO_TESTE);

        $this->assertSame($semBarra, $comBarra);
    }
}
