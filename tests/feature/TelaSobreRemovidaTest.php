<?php

declare(strict_types=1);

namespace Tests\Feature;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Router\Router;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Test\AuthenticationTesting;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Traits\CriaContasTrait;

/**
 * A antiga tela Sobre não deixa rotas nem links no sistema.
 * Se uma nova tela voltar a usar o endereço `sobre`, troque este teste pelos da nova tela.
 */
final class TelaSobreRemovidaTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use AuthenticationTesting;
    use CriaContasTrait;

    protected $namespace = null;

    protected function setUp(): void
    {
        $this->resetServices();
        parent::setUp();
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        parent::tearDown();
    }

    public function testNenhumaRotaRegistradaApontaParaATelaRemovida(): void
    {
        $rotas = service('routes')->loadRoutes();

        $this->assertArrayHasKey('/', $rotas->getRoutes('GET'));
        $this->assertArrayHasKey('perfil', $rotas->getRoutes('GET'));

        foreach (Router::HTTP_METHODS as $verbo) {
            foreach ($rotas->getRoutes($verbo) as $caminho => $destino) {
                $this->assertDoesNotMatchRegularExpression('#^sobre(/|$)#', (string) $caminho);

                if (is_string($destino)) {
                    $this->assertDoesNotMatchRegularExpression('/Home::(sobre|testarValidacao)/', $destino);
                }
            }
        }
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function requisicoesParaATelaRemovida(): array
    {
        return [
            'visitante abre a pagina'              => ['GET', null],
            'usuario comum abre a pagina'          => ['GET', 'user'],
            'superadmin abre a pagina'             => ['GET', 'superadmin'],
            'usuario comum envia o antigo exemplo' => ['POST', 'user'],
        ];
    }

    #[DataProvider('requisicoesParaATelaRemovida')]
    public function testEnderecoDaTelaRemovidaRetorna404(string $verbo, ?string $grupo): void
    {
        $dados = $verbo === 'POST' ? [csrf_token() => csrf_hash()] : null;

        if ($grupo !== null) {
            $this->actingAs($this->criarUsuario($grupo));
        }

        $this->expectException(PageNotFoundException::class);

        $this->withSession($_SESSION)->call($verbo, 'sobre', $dados);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function perfisComMenu(): array
    {
        return [
            'usuario comum' => ['user'],
            'superadmin'    => ['superadmin'],
        ];
    }

    #[DataProvider('perfisComMenu')]
    public function testMenuNaoOfereceATelaRemovida(string $grupo): void
    {
        $usuario = $this->criarUsuario($grupo);

        $resposta = $this->actingAs($usuario)->withSession($_SESSION)->get('/');

        $resposta->assertOK();
        $resposta->assertSee('Dashboard', '.menu-title');
        $resposta->assertDontSee('Sobre', '.menu-title');

        // O menu escapa o href como atributo: sem decodificar, a busca pelo link nunca o encontraria.
        $html = html_entity_decode((string) $resposta->getBody(), ENT_QUOTES | ENT_HTML5);
        $this->assertStringContainsString(url_to('dashboard'), $html);
        $this->assertStringNotContainsString(site_url('sobre'), $html);
    }

    private function criarUsuario(string $grupo): User
    {
        return $this->criarConta('sobre.' . $grupo . '.' . bin2hex(random_bytes(4)), $grupo);
    }
}
