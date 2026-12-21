<?php

namespace App\Services;

use App\Models\EventoAuditoriaModel;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Authorization\PermissionMatcher;
use App\Models\GrupoUsuarioModel;
use RuntimeException;
use Throwable;

class PermissionService
{
    private BaseConnection $banco;
    private AuditoriaService $auditoria;

    public function __construct(?AuditoriaService $auditoria = null, ?BaseConnection $banco = null)
    {
        $this->banco     = $banco ?? db_connect();
        $this->auditoria = $auditoria ?? new AuditoriaService(new EventoAuditoriaModel($this->banco));
    }

    /**
     * Sincroniza os grupos da conta e registra a mudança na auditoria, na mesma transação.
     *
     * @return array{grupos: list<string>, descartadas: array<string, string>}
     */
    public function atualizarGruposDoUsuario(User $alvo, array $grupos): array
    {
        $resultado = $this->executarAlteracaoDeAcessos($alvo, function () use ($alvo, $grupos): array {
            return $this->syncGruposDoUsuario($alvo, $grupos);
        });

        return ['grupos' => $alvo->getGroups(), 'descartadas' => $resultado];
    }

    /**
     * Sincroniza as permissões avulsas da conta e registra a mudança na auditoria, na mesma transação.
     *
     * @return array{permissoes: list<string>, descartadas: array<string, string>}
     */
    public function atualizarPermissoesDoUsuario(User $alvo, array $permissoes): array
    {
        $resultado = $this->executarAlteracaoDeAcessos($alvo, function () use ($alvo, $permissoes): array {
            return $this->syncPermissoesDoUsuario($alvo, $permissoes);
        });

        return ['permissoes' => $alvo->getPermissions(), 'descartadas' => $resultado];
    }

    /**
     * Aplica grupos e permissões juntos: ou as duas mudanças e seus eventos são confirmados, ou nada é.
     *
     * @return array{grupos: list<string>, permissoes: list<string>, descartadas: array<string, string>}
     */
    public function atualizarGruposEPermissoesDoUsuario(User $alvo, array $grupos, array $permissoes): array
    {
        $resultado = $this->executarAlteracaoDeAcessos($alvo, function () use ($alvo, $grupos, $permissoes): array {
            return array_merge(
                $this->syncGruposDoUsuario($alvo, $grupos),
                $this->syncPermissoesDoUsuario($alvo, $permissoes),
            );
        });

        return [
            'grupos'      => $alvo->getGroups(),
            'permissoes'  => $alvo->getPermissions(),
            'descartadas' => $resultado,
        ];
    }

    public function podeGerenciarGrupo(User $operador, string $grupo): bool
    {
        return $grupo !== 'superadmin' && $operador->can("gerenciar.$grupo");
    }

    public function podeAlterarPermissaoDoUsuario(User $operador, User $alvo, array $novasPermissoes): bool
    {
        if ($alvo->inGroup('superadmin')) {
            return false;
        }

        if (in_array('gerenciar.admin', $novasPermissoes, true)) {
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
            if (! $this->podeAlterarPermissao($operador, $permissao)) {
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
            if (! $this->podeGerenciarGrupo($operador, $grupo)) {
                return false;
            }
        }

        if (! $operador->inGroup('admin') && ! $operador->inGroup('superadmin')) {
            $gruposRemovidos = array_diff($alvo->getGroups(), $novosGrupos);
            foreach ($gruposRemovidos as $grupo) {
                if (in_array("gerenciar.$grupo", $alvo->getPermissions(), true)) {
                    return false;
                }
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

    public function listarUsuarios(): array
    {
        return (new GrupoUsuarioModel())->listarUsuariosComGruposEPermissoes();
    }

    public function listarGruposComPermissoesEUsuarios(): array
    {
        $gruposInfo          = $this->listarGrupos();
        $permissoesDosGrupos = $this->listarPermissoesDosGrupos();
        $chavesPorGrupo      = array_map('array_keys', $permissoesDosGrupos);
        $usuariosPorGrupo    = (new GrupoUsuarioModel())->listarUsuariosPorGrupoEPermissoesAvulsas($chavesPorGrupo);

        $resultado = [];
        foreach ($permissoesDosGrupos as $grupo => $permissoes) {
            $resultado[$grupo] = [
                'title'       => $gruposInfo[$grupo]['title'] ?? $grupo,
                'description' => $gruposInfo[$grupo]['description'] ?? '',
                'permissoes'  => $permissoes,
                'usuarios'    => $usuariosPorGrupo[$grupo] ?? [],
            ];
        }

        return $resultado;
    }

    public function listarPoderesDoOperador(User $operador): array
    {
        $gruposAlterar = [];
        foreach (array_keys($this->listarGrupos()) as $grupo) {
            if ($this->podeGerenciarGrupo($operador, $grupo)) {
                $gruposAlterar[] = $grupo;
            }
        }

        $permissoesAlterar = [];
        foreach (array_keys($this->listarPermissoes()) as $permissao) {
            if ($this->podeAlterarPermissao($operador, $permissao)) {
                $permissoesAlterar[] = $permissao;
            }
        }

        return [
            'grupos_alterar' => $gruposAlterar,
            'permissoes_alterar' => $permissoesAlterar,
        ];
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

        foreach ($resultado['permissoes'] as $permissao) {
            if (str_starts_with($permissao, 'gerenciar.')) {
                $grupoGerenciado = str_replace('gerenciar.', '', $permissao);
                if (! $user->inGroup($grupoGerenciado)) {
                    $user->addGroup($grupoGerenciado);
                }
            }
        }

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

        $gruposRemovidos = array_diff($user->getGroups(), $gruposQueExistem);
        $user->syncGroups(...$gruposQueExistem);

        $permissoesGerenciarRemovidas = [];
        foreach ($gruposRemovidos as $grupo) {
            $permissoesGerenciarRemovidas[] = "gerenciar.$grupo";
        }

        $avulsasAtuais = $user->getPermissions();
        $avulsasRestantes = array_values(array_diff($avulsasAtuais, $permissoesGerenciarRemovidas));

        $resultado = $this->filtrarAvulsasDuplicadas($avulsasRestantes, $gruposQueExistem);
        if ($resultado['descartadas'] !== [] || $avulsasRestantes !== $avulsasAtuais) {
            $user->syncPermissions(...$resultado['permissoes']);
        }

        return $resultado['descartadas'];
    }

    // ---------------------------------------------------------------------------------------------------
    // A PARTIR DESTE PONTO SÃO OS MÉTODOS PRIVADOS.

    /**
     * Executa a alteração em transação e grava um evento para cada conjunto que mudou de fato
     * (grupos e/ou permissões avulsas). Sem mudança, nada é auditado.
     *
     * @param callable(): array<string, string> $alteracao Devolve as avulsas descartadas.
     *
     * @return array<string, string>
     */
    private function executarAlteracaoDeAcessos(User $alvo, callable $alteracao): array
    {
        $gruposAntes     = $this->ordenados($alvo->getGroups());
        $permissoesAntes = $this->ordenados($alvo->getPermissions());

        $profundidade = $this->banco->transDepth;
        if (! $this->banco->transBegin()) {
            throw new RuntimeException('Não foi possível iniciar a transação.');
        }

        try {
            $descartadas = $alteracao();

            $eventos = array_merge(
                $this->eventoDeAcesso(
                    $alvo,
                    'alterar_grupos_conta',
                    'Grupos alterados',
                    $gruposAntes,
                    $alvo->getGroups(),
                ),
                $this->eventoDeAcesso(
                    $alvo,
                    'alterar_permissoes_conta',
                    'Permissões avulsas alteradas',
                    $permissoesAntes,
                    $alvo->getPermissions(),
                ),
            );
            $this->auditoria->registrarVarios($eventos);

            if ($this->banco->transStatus() === false || ! $this->banco->transCommit()) {
                throw new RuntimeException('Falha na transação de grupos e permissões.');
            }
        } catch (Throwable $erro) {
            if ($this->banco->transDepth > $profundidade) {
                $this->banco->transRollback();
            }
            if ($profundidade === 0) {
                $this->banco->resetTransStatus();
            }
            throw $erro;
        }

        return $descartadas;
    }

    /**
     * @param list<string> $antes
     *
     * @return list<array<string, string>>
     */
    private function eventoDeAcesso(User $alvo, string $acao, string $rotulo, array $antes, array $depois): array
    {
        $depois = $this->ordenados($depois);
        if ($antes === $depois) {
            return [];
        }

        return [[
            'modulo'        => 'permissoes',
            'acao'          => $acao,
            'entidade_tipo' => 'conta',
            'entidade_id'   => (string) $alvo->id,
            'descricao'     => sprintf(
                '%s de [%s] para [%s].',
                $rotulo,
                implode(', ', $antes),
                implode(', ', $depois),
            ),
            'resultado'     => 'concluida',
        ]];
    }

    /**
     * @param list<string> $itens
     *
     * @return list<string>
     */
    private function ordenados(array $itens): array
    {
        $itens = array_values(array_unique($itens));
        sort($itens);

        return $itens;
    }

    private function listarPermissoesDosGrupos(): array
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
    private function podeAlterarPermissao(User $operador, string $permissao): bool
    {
        if ($operador->inGroup('superadmin')) {
            return $permissao !== 'gerenciar.admin';
        }

        if ($operador->inGroup('admin')) {
            return $permissao !== 'gerenciar.admin';
        }

        foreach ($this->gruposQueConcedem($permissao) as $grupo) {
            if ($this->podeGerenciarGrupo($operador, $grupo)) {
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
