<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Traits\RespostaAdministrativaTrait;
use App\Services\PermissionService;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\HTTP\Exceptions\HTTPException;

class PermissionController extends BaseController
{
    use RespostaAdministrativaTrait;

    private PermissionService $service;
    protected $helpers = ['validacao_de_request'];

    public function __construct(?PermissionService $service = null)
    {
        $this->service = $service ?? new PermissionService();
    }

    //-----------------------------------------------------------------------------------------------
    // TELA
    public function index(): string
    {
        // Lista fechada: qualquer outro valor cai na visão padrão.
        $visao = $this->request->getGet('visao') === 'grupos' ? 'grupos' : 'usuarios';

        return view('permission/index', ['visao' => $visao]);
    }

    //-----------------------------------------------------------------------------------------------
    // GET's
    public function listarPermissoes(): ResponseInterface
    {
        $lista = $this->service->listarPermissoes();
        return $this->listaJSON('permissoes', $lista);
    }

    public function listarGrupos(): ResponseInterface
    {
        $lista = $this->service->listarGruposComPermissoesEUsuarios();
        return $this->listaJSON('grupos', $lista);
    }

    public function listarUsuarios(): ResponseInterface
    {
        $lista = $this->service->listarUsuarios();
        return $this->listaJSON('usuarios', $lista);
    }

    public function listarPoderesDoOperador(): ResponseInterface
    {
        $operador = auth()->user();
        if (! $operador instanceof User) {
            return $this->responderOperacaoAdministrativa([
                'sucesso'  => false,
                'tipo'     => 'permissao',
                'codigo'   => 'PERMISSAO_NEGADA',
                'mensagem' => 'Você não tem permissão para realizar esta ação.',
            ], 403);
        }

        return $this->responderOperacaoAdministrativa(array_merge([
            'sucesso' => true,
            'tipo'    => 'sucesso',
            'codigo'  => 'OPERACAO_REALIZADA',
        ], $this->service->listarPoderesDoOperador($operador)), 500);
    }

    //-----------------------------------------------------------------------------------------------
    // POST'S
    public function atualizarGruposDoUsuario(int $userId): ResponseInterface
    {
        $grupos = $this->lerLista('grupos');
        if ($grupos === null || ! $this->service->todosGruposExistem($grupos)) {
            return $this->responder($this->dadosInvalidos());
        }

        return $this->responder(
            $this->service->alterarGruposDoUsuario($userId, $grupos, $this->lerSenhaAdmin())
        );
    }

    public function atualizarPermissoesDoUsuario(int $userId): ResponseInterface
    {
        $permissoes = $this->lerLista('permissoes');
        if ($permissoes === null || ! $this->service->todasPermissoesExistem($permissoes)) {
            return $this->responder($this->dadosInvalidos());
        }

        return $this->responder(
            $this->service->alterarPermissoesDoUsuario($userId, $permissoes, $this->lerSenhaAdmin())
        );
    }

    public function atualizarPermissoesEGruposDoUsuario(int $userId): ResponseInterface
    {
        $grupos     = $this->lerLista('grupos');
        $permissoes = $this->lerLista('permissoes');

        if (
            $grupos === null || $permissoes === null
            || ! $this->service->todosGruposExistem($grupos)
            || ! $this->service->todasPermissoesExistem($permissoes)
        ) {
            return $this->responder($this->dadosInvalidos());
        }

        return $this->responder(
            $this->service->alterarGruposEPermissoesDoUsuario($userId, $grupos, $permissoes, $this->lerSenhaAdmin())
        );
    }

    // ---------------------------------------------------------------------------------------------------
    // A PARTIR DESTE PONTO SÃO OS MÉTODOS PRIVADOS.

    /**
     * Lê a lista enviada (semântica sync: ausente ou null vale lista vazia). Devolve null se o formato for inválido.
     *
     * @return list<string>|null
     */
    private function lerLista(string $chave): ?array
    {
        $dados = $this->lerDadosRequisicao();
        if ($dados === null || ! is_array_or_null($dados[$chave] ?? null)) {
            return null;
        }

        return array_values(if_null_return_empty($dados[$chave] ?? null));
    }

    private function lerDadosRequisicao(): ?array
    {
        if ($this->request->is('json')) {
            try {
                $array = $this->request->getJSON(true);
            } catch (HTTPException $e) {
                return null;
            }
            return is_array($array) ? $array : null;
        }
        $array = $this->request->getPost();
        return is_array($array) ? $array : [];
    }

    /** A senha vem só do corpo do POST, nunca da URL. Ausente ou fora do formato, a confirmação a recusa. */
    private function lerSenhaAdmin(): string
    {
        $senhaAdmin = $this->request->getPost('senha_admin');

        return is_string($senhaAdmin) ? $senhaAdmin : '';
    }

    /** @param array<string, mixed> $resultado */
    private function responder(array $resultado): ResponseInterface
    {
        return $this->responderOperacaoAdministrativa($resultado, match ($resultado['tipo'] ?? '') {
            'validacao'      => 400,
            'permissao'      => 403,
            'nao_encontrado' => 404,
            default          => 500,
        });
    }

    /** @return array{sucesso: false, tipo: string, codigo: string, mensagem: string} */
    private function dadosInvalidos(): array
    {
        return [
            'sucesso'  => false,
            'tipo'     => 'validacao',
            'codigo'   => 'DADOS_INVALIDOS',
            'mensagem' => 'Não foi possível processar a requisição. Verifique os dados enviados.',
        ];
    }

    private function listaJSON(string $chave, array $lista): ResponseInterface
    {
        return $this->responderOperacaoAdministrativa([
            'sucesso' => true,
            'tipo'    => 'sucesso',
            'codigo'  => 'OPERACAO_REALIZADA',
            $chave    => $lista,
        ], 500);
    }
}
