<?php

namespace App\Services;

use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Authorization\PermissionMatcher;

class PermissionService
{
    public function podeAlterarPermissaoDoUsuario(User $operador, User $alvo, array $novasPermissoes): bool
    {
        if ($alvo->inGroup('superadmin')) {
            return false;
        }

        if ($operador->inGroup('superadmin')) {
            return true;
        }

        if ($operador->id === $alvo->id) {
            return false;
        }

        $permissoesFinal = $this->alteracoes($alvo->getPermissions(), $novasPermissoes);
        foreach ($permissoesFinal as $permissao) {
            if (! $this->podeGerenciarPermissao($operador, $permissao)) {
                return false;
            }
        }

        return true;
    }

    public function podeAlterarGrupoDoUsuario(User $operador, User $alvo, array $novosGrupos): bool
    {
        if ($alvo->inGroup('superadmin')) {
            return false;
        }

        if (in_array('superadmin', $novosGrupos, true)) {
            return false;
        }

        if ($operador->id === $alvo->id) {
            return false;
        }

        $gruposFinal = $this->alteracoes($alvo->getGroups(), $novosGrupos);
        foreach ($gruposFinal as $grupo) {
            if (! $operador->can("gerenciar.$grupo")) {
                return false;
            }
        }

        return true;
    }

    public function todosGruposExistem(array $grupos): bool
    {
        return $this->todosExistemNoCatalogo($grupos, $this->listarGrupos());
    }

    public function todasPermissoesExistem(array $permissoes): bool
    {
        return $this->todosExistemNoCatalogo($permissoes, $this->listarPermissoes());
    }

    public function listarPermissoes(): array
    {
        $permissoes = config('AuthGroups')->permissions;
        return $permissoes;
    }

    public function listarGrupos(): array
    {
        $grupos = config('AuthGroups')->groups;
        return $grupos;
    }

    public function listarPermissoesDosGrupos(): array
    {
        $catalogo = $this->listarPermissoes();
        $matrix = config('AuthGroups')->matrix;
        $resultado = [];

        foreach ($matrix as $grupo => $permissaoMatrix) {
            $permissoesDoGrupo = [];

            foreach ($catalogo as $permissao => $descricao) {
                if (PermissionMatcher::matches($permissao, $permissaoMatrix)) {
                    $permissoesDoGrupo[$permissao] = $descricao;
                }
            }
            $resultado[$grupo] = $permissoesDoGrupo;
        }
        return $resultado;
    }

    public function listarPermissoesDoGrupo(string $grupo): array
    {
        return $this->listarPermissoesDosGrupos()[$grupo] ?? [];
    }

    public function listarGruposDoUsuario(User $user): array
    {
        return $user->getGroups();
    }

    public function listarPermissoesDoUsuario(User $user): array
    {
        return $user->getPermissions();
    }

    public function syncPermissoesDoUsuario(User $user, array $permissoes): array
    {
        $catalogo = $this->listarPermissoes();
        $permissoesQueExistem = [];
        foreach ($permissoes as $permissao) {
            if (is_string($permissao) && array_key_exists($permissao, $catalogo)) {
                $permissoesQueExistem[] = $permissao;
            }
        }

        $resultado = $this->filtrarAvulsasDuplicadas($permissoesQueExistem, $user->getGroups());
        $user->syncPermissions(...$resultado['permissoes']);

         return $resultado['descartadas'];
    }

    public function syncGruposDoUsuario(User $user, array $grupos): array
    {
        $catalogo = $this->listarGrupos();
        $gruposQueExistem = [];
        foreach ($grupos as $grupo) {
            if (is_string($grupo) && array_key_exists($grupo, $catalogo)) {
                $gruposQueExistem[] = $grupo;
            }
        }

        $user->syncGroups(...$gruposQueExistem);

        $avulsasAtuais = $user->getPermissions();
        $resultado = $this->filtrarAvulsasDuplicadas($avulsasAtuais, $gruposQueExistem);
        if ($resultado['descartadas'] !== []) {
            $user->syncPermissions(...$resultado['permissoes']);
        }

        return $resultado['descartadas'];
    }

    // ---------------------------------------------------------------------------------------------------
    // A PARTIR DESTE PONTO SÃO OS MÉTODOS PRIVADOS.
    private function todosExistemNoCatalogo(array $array, array $catalogo): bool
    {
        foreach ($array as $item) {
            if (! is_string($item) || ! array_key_exists($item, $catalogo)) {
                return false;
            }
        }
        return true;
    }

    /** O que entrou + o que saiu. */
    private function alteracoes(array $atuais, array $novos): array
    {
        return array_values(array_unique(array_merge(
            array_diff($novos, $atuais),
            array_diff($atuais, $novos)
        )));
    }

    /** Grupos cuja matrix concede essa permissão (considera curingas). */
    private function gruposQueConcedem(string $permissao): array
    {
        $grupos = [];
        foreach (config('AuthGroups')->matrix as $grupo => $permissoesDoGrupo) {
            if (PermissionMatcher::matches($permissao, $permissoesDoGrupo)) {
                $grupos[] = $grupo;
            }
        }
        return $grupos;
    }

    /** O operador gerencia algum grupo que concede essa permissão? (que não seja superadmin) */
    private function podeGerenciarPermissao(User $operador, string $permissao): bool
    {
        foreach ($this->gruposQueConcedem($permissao) as $grupo) {
            if ($grupo !== 'superadmin' && $operador->can("gerenciar.$grupo")) {
                return true;
            }
        }
        return false;
    }

    /**
     * Remove permissões avulsas já cobertas pelos grupos do usuário.
     *
     * @return array{permissoes: list<string>, descartadas: array<string, string>}
     */
    private function filtrarAvulsasDuplicadas(array $permissoes, array $grupos): array
    {
        $matrix = config('AuthGroups')->matrix;
        $filtradas = [];
        $descartadas = [];

        foreach ($permissoes as $permissao) {
            $grupoQueConcede = null;
            foreach ($grupos as $grupo) {
                if (PermissionMatcher::matches($permissao, $matrix[$grupo] ?? [])) {
                    $grupoQueConcede = $grupo;
                    break;
                }
            }

            if ($grupoQueConcede !== null) {
                $descartadas[$permissao] = $grupoQueConcede;
                continue;
            }

            $filtradas[] = $permissao;
        }

        return [
            'permissoes'  => $filtradas,
            'descartadas' => $descartadas,
        ];
    }
}
