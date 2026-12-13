<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\PermissionService;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\HTTP\Exceptions\HTTPException;

class PermissionController extends BaseController
{
    private PermissionService $service;
    protected $helpers = ['validacao_de_request'];

    public function __construct(?PermissionService $service = null)
    {
        $this->service = $service ?? new PermissionService();
    }

    //-----------------------------------------------------------------------------------------------
    // GET's
    public function listarGrupos(): ResponseInterface
    {
        $lista = $this->service->listarGrupos();
        return $this->gruposJSON($lista);
    }

    public function listarPermissoes(): ResponseInterface
    {
        $lista = $this->service->listarPermissoes();
        return $this->permissoesJSON($lista);
    }

    public function listarPermissoesDosGrupos(): ResponseInterface
    {
        $lista = $this->service->listarPermissoesDosGrupos();
        return $this->permissoesJSON($lista);
    }

    public function listarPermissoesDoGrupo(string $grupo): ResponseInterface
    {
        if (! $this->service->todosGruposExistem([$grupo])) {
            return $this->grupoInvalidoJSON();
        }
        $lista = $this->service->listarPermissoesDoGrupo($grupo);
        return $this->permissoesJSON($lista);
    }

    public function listarGruposEPermissoesDoUsuario(int $userId): ResponseInterface
    {
        $user = $this->buscarUsuarioPorId($userId);
        if ($user === null) {
            return $this->usuarioNaoEncontradoJSON();
        }

        $permissoes = $this->service->listarPermissoesDoUsuario($user);
        $grupos = $this->service->listarGruposDoUsuario($user);
        return $this->permissoesEGruposJSON($permissoes, $grupos);
    }

    //-----------------------------------------------------------------------------------------------
    // POST'S
    public function atualizarGruposDoUsuario(int $userId): ResponseInterface
    {
        $userAlvo = $this->buscarUsuarioPorId($userId);
        if ($userAlvo === null) {
            return $this->usuarioNaoEncontradoJSON();
        }

        $dados = $this->lerDadosRequisicao();
        if ($dados === null) {
            return $this->dadosInvalidosJSON();
        }

        if (! is_array_or_null($dados['grupos'] ?? null)) {
            return $this->dadosInvalidosJSON();
        }

        $grupos = if_null_return_empty($dados['grupos'] ?? null);
        if (! $this->service->todosGruposExistem($grupos)) {
            return $this->dadosInvalidosJSON();
        }

        $operador = auth()->user();
        if (! $operador instanceof User) {
            return $this->acessoNegadoJSON();
        }

        if (! $this->service->podeAlterarGrupoDoUsuario($operador, $userAlvo, $grupos)) {
            return $this->acessoNegadoJSON();
        }

        $resultado = $this->syncGruposDoUsuario($userAlvo, $grupos);

        return $this->gruposJSON($resultado['grupos'], $resultado['descartadas']);
    }

    public function atualizarPermissoesDoUsuario(int $userId): ResponseInterface
    {
        $userAlvo = $this->buscarUsuarioPorId($userId);

        if ($userAlvo === null) {
            return $this->usuarioNaoEncontradoJSON();
        }

        $dados = $this->lerDadosRequisicao();
        if ($dados === null) {
            return $this->dadosInvalidosJSON();
        }

        if (! is_array_or_null($dados['permissoes'] ?? null)) {
            return $this->dadosInvalidosJSON();
        }

        $permissoes = if_null_return_empty($dados['permissoes'] ?? null);
        if (! $this->service->todasPermissoesExistem($permissoes)) {
            return $this->dadosInvalidosJSON();
        }

        $operador = auth()->user();
        if (! $operador instanceof User) {
            return $this->acessoNegadoJSON();
        }

        if (! $this->service->podeAlterarPermissaoDoUsuario($operador, $userAlvo, $permissoes)) {
            return $this->acessoNegadoJSON();
        }

        $resultado = $this->syncPermissoesDoUsuario($userAlvo, $permissoes);

        return $this->permissoesJSON($resultado['permissoes'], $resultado['descartadas']);
    }

    public function atualizarPermissoesEGruposDoUsuario(int $userId): ResponseInterface
    {
        $userAlvo = $this->buscarUsuarioPorId($userId);
        if ($userAlvo === null) {
            return $this->usuarioNaoEncontradoJSON();
        }

        $dados = $this->lerDadosRequisicao();
        if ($dados === null) {
            return $this->dadosInvalidosJSON();
        }

        if (! is_array_or_null($dados['grupos'] ?? null) || ! is_array_or_null($dados['permissoes'] ?? null)) {
            return $this->dadosInvalidosJSON();
        }

        $permissoes = if_null_return_empty($dados['permissoes'] ?? null);
        $grupos = if_null_return_empty($dados['grupos'] ?? null);

        if (! $this->service->todosGruposExistem($grupos) || ! $this->service->todasPermissoesExistem($permissoes)) {
            return $this->dadosInvalidosJSON();
        }

        $operador = auth()->user();
        if (! $operador instanceof User) {
            return $this->acessoNegadoJSON();
        }

        if (
            ! $this->service->podeAlterarPermissaoDoUsuario($operador, $userAlvo, $permissoes)
            || ! $this->service->podeAlterarGrupoDoUsuario($operador, $userAlvo, $grupos)
        ) {
            return $this->acessoNegadoJSON();
        }

        $db = db_connect();
        $db->transBegin();

        try {
            $resGrupos     = $this->syncGruposDoUsuario($userAlvo, $grupos);
            $resPermissoes = $this->syncPermissoesDoUsuario($userAlvo, $permissoes);

            if ($db->transStatus() === false) {
                $db->transRollback();

                return $this->erroJSON(
                    'erro_interno',
                    'ERRO_INTERNO',
                    'Não foi possível atualizar os grupos e permissões do usuário.',
                    500
                );
            }

            $db->transCommit();
        } catch (\Throwable $e) {
            $db->transRollback();
            log_message('error', '[PermissionController] Falha ao atualizar grupos e permissões ({tipo}): {mensagem}', [
                'tipo'     => $e::class,
                'mensagem' => $e->getMessage(),
            ]);
            return $this->erroJSON(
                'erro_interno',
                'ERRO_INTERNO',
                'Não foi possível atualizar os grupos e permissões do usuário.',
                500
            );
        }

        return $this->permissoesEGruposJSON(
            $resPermissoes['permissoes'],
            $resGrupos['grupos'],
            array_merge($resGrupos['descartadas'], $resPermissoes['descartadas'])
        );
    }

    // ---------------------------------------------------------------------------------------------------
    // A PARTIR DESTE PONTO SÃO OS MÉTODOS PRIVADOS.

    private function buscarUsuarioPorId(int $userId): ?User
    {
        return auth()->getProvider()->findById($userId);
    }

    private function lerDadosRequisicao(): array | null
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

    private function syncGruposDoUsuario(User $user, ?array $grupos): array
    {
        $descartadas = $this->service->syncGruposDoUsuario(
            $user,
            if_null_return_empty($grupos)
        );
        return [
            'grupos'      => $this->service->listarGruposDoUsuario($user),
            'descartadas' => $descartadas,
        ];
    }

    private function syncPermissoesDoUsuario(User $user, ?array $permissoes): array
    {
        $descartadas = $this->service->syncPermissoesDoUsuario(
            $user,
            if_null_return_empty($permissoes)
        );
        return [
            'permissoes'  => $this->service->listarPermissoesDoUsuario($user),
            'descartadas' => $descartadas,
        ];
    }

    private function comDescartadas(array $resposta, array $descartadas): array
    {
        if ($descartadas !== []) {
            $resposta['avulsas_descartadas'] = $descartadas;
            $resposta['mensagem'] = 'Permissões avulsas já concedidas pelos grupos do usuário foram descartadas.';
        }
        return $resposta;
    }

    private function gruposJSON(array $grupos, array $descartadas = []): ResponseInterface
    {
        return $this->responderJSON($this->comDescartadas([
            'sucesso' => true,
            'tipo'    => 'sucesso',
            'codigo'  => 'OPERACAO_REALIZADA',
            'grupos'  => $grupos,
        ], $descartadas));
    }

    private function permissoesJSON(array $permissoes, array $descartadas = []): ResponseInterface
    {
        return $this->responderJSON($this->comDescartadas([
            'sucesso'    => true,
            'tipo'       => 'sucesso',
            'codigo'     => 'OPERACAO_REALIZADA',
            'permissoes' => $permissoes,
        ], $descartadas));
    }

    private function permissoesEGruposJSON(array $permissoes, array $grupos, array $descartadas = []): ResponseInterface
    {
        return $this->responderJSON($this->comDescartadas([
            'sucesso'    => true,
            'tipo'       => 'sucesso',
            'codigo'     => 'OPERACAO_REALIZADA',
            'permissoes' => $permissoes,
            'grupos'     => $grupos,
        ], $descartadas));
    }

    private function responderJSON(array $payload, int $status = 200): ResponseInterface
    {
        $payload['csrf'] = [
            'nome' => csrf_token(),
            'hash' => csrf_hash(),
        ];
        $payload['csrf_hash'] = csrf_hash();

        return $this->response
            ->setStatusCode($status)
            ->setHeader('Cache-Control', 'no-store')
            ->setJSON($payload);
    }

    private function erroJSON(string $tipo, string $codigo, string $mensagem, int $status): ResponseInterface
    {
        return $this->responderJSON([
            'sucesso'  => false,
            'tipo'     => $tipo,
            'codigo'   => $codigo,
            'mensagem' => $mensagem,
        ], $status);
    }

    private function acessoNegadoJSON(): ResponseInterface
    {
        return $this->erroJSON(
            'permissao',
            'PERMISSAO_NEGADA',
            'Você não tem permissão para realizar esta ação.',
            403
        );
    }

    private function grupoInvalidoJSON(): ResponseInterface
    {
        return $this->erroJSON(
            'validacao',
            'GRUPO_NAO_ENCONTRADO',
            'Grupo não encontrado.',
            400
        );
    }

    private function dadosInvalidosJSON(): ResponseInterface
    {
        return $this->erroJSON(
            'validacao',
            'DADOS_INVALIDOS',
            'Não foi possível processar a requisição. Verifique os dados enviados.',
            400
        );
    }

    private function usuarioNaoEncontradoJSON(): ResponseInterface
    {
        return $this->erroJSON(
            'nao_encontrado',
            'USUARIO_NAO_ENCONTRADO',
            'Usuário não encontrado.',
            404
        );
    }
}
