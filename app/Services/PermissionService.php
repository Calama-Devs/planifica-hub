<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Authorization\PermissionMatcher;
use App\Models\EventoAuditoriaModel;
use App\Models\GrupoUsuarioModel;
use RuntimeException;
use Throwable;

/**
 * Regras de grupos e permissões avulsas dos usuários (permissoes-v2).
 *
 * @phpstan-type Resultado array{sucesso: bool, tipo: string, codigo: string, mensagem: string}
 */
class PermissionService
{
    private const ACAO_GRUPOS = 'alterar_grupos_conta';
    private const ACAO_PERMISSOES = 'alterar_permissoes_conta';
    private const ACAO_GRUPOS_PERMISSOES = 'alterar_grupos_permissoes_conta';
    private const MENSAGEM_DESCARTE = 'Permissões avulsas já concedidas pelos grupos do usuário foram descartadas.';

    private BaseConnection $banco;
    private ?ConfirmacaoAdministrativaService $confirmacao;
    private ?AuditoriaService $auditoria;

    public function __construct(
        ?ConfirmacaoAdministrativaService $confirmacao = null,
        ?AuditoriaService $auditoria = null,
        ?BaseConnection $banco = null,
    ) {
        $this->banco = $banco ?? db_connect();
        $this->confirmacao = $confirmacao;
        $this->auditoria = $auditoria;
    }

    /**
     * Sincroniza a lista completa de grupos do usuário, após confirmar a senha do operador.
     *
     * @param list<string> $grupos
     * @return array<string, mixed>
     */
    public function alterarGruposDoUsuario(int $userId, array $grupos, #[\SensitiveParameter] string $senhaAdmin): array
    {
        return $this->executarAlteracao(self::ACAO_GRUPOS, $userId, $senhaAdmin, $grupos, null);
    }

    /**
     * Sincroniza a lista completa de permissões avulsas do usuário, após confirmar a senha do operador.
     *
     * @param list<string> $permissoes
     * @return array<string, mixed>
     */
    public function alterarPermissoesDoUsuario(
        int $userId,
        array $permissoes,
        #[\SensitiveParameter] string $senhaAdmin
    ): array {
        return $this->executarAlteracao(self::ACAO_PERMISSOES, $userId, $senhaAdmin, null, $permissoes);
    }

    /**
     * Sincroniza grupos e permissões avulsas juntos: grava os grupos primeiro e as avulsas em seguida.
     *
     * @param list<string> $grupos
     * @param list<string> $permissoes
     * @return array<string, mixed>
     */
    public function alterarGruposEPermissoesDoUsuario(
        int $userId,
        array $grupos,
        array $permissoes,
        #[\SensitiveParameter] string $senhaAdmin
    ): array {
        return $this->executarAlteracao(self::ACAO_GRUPOS_PERMISSOES, $userId, $senhaAdmin, $grupos, $permissoes);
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
            'grupos_alterar'                => $gruposAlterar,
            'permissoes_alterar'            => $permissoesAlterar,
            'operador_id'                   => (int) $operador->id,
            'pode_remover_grupo_gerenciado' => $operador->inGroup('admin', 'superadmin'),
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

    private function syncPermissoesDoUsuario(User $user, array $permissoes): array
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

    private function syncGruposDoUsuario(User $user, array $grupos): array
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
     * Fluxo comum das alterações: confirmação de senha, alvo, hierarquia e gravação com auditoria.
     *
     * @param list<string>|null $grupos     null quando a operação não altera grupos
     * @param list<string>|null $permissoes null quando a operação não altera avulsas
     * @return array<string, mixed>
     */
    private function executarAlteracao(
        string $acao,
        int $userId,
        #[\SensitiveParameter] string $senhaAdmin,
        ?array $grupos,
        ?array $permissoes
    ): array {
        $acaoConfirmacao = $acao === self::ACAO_PERMISSOES ? self::ACAO_PERMISSOES : self::ACAO_GRUPOS;
        $operador = $this->confirmacao()->confirmar($acaoConfirmacao, $userId, $senhaAdmin);

        if (! $operador instanceof User) {
            return $operador;
        }

        $alvo = auth()->getProvider()->findById($userId);
        if (! $alvo instanceof User) {
            return $this->falha('nao_encontrado', 'USUARIO_NAO_ENCONTRADO', 'Usuário não encontrado.');
        }

        if (! $this->podeExecutar($operador, $alvo, $grupos, $permissoes)) {
            return $this->falha('permissao', 'PERMISSAO_NEGADA', 'Você não tem permissão para realizar esta ação.');
        }

        try {
            return $this->gravarAlteracao($acao, $alvo, $grupos, $permissoes);
        } catch (Throwable $erro) {
            log_message('error', 'Falha ao alterar acessos: conta {conta}, ação {acao}, exceção {classe}.', [
                'conta'  => $userId,
                'acao'   => $acao,
                'classe' => $erro::class,
            ]);

            return $this->falha(
                'inesperado',
                'ERRO_INTERNO',
                'Não foi possível atualizar os grupos e permissões do usuário.'
            );
        }
    }

    /**
     * @param list<string>|null $grupos
     * @param list<string>|null $permissoes
     */
    private function podeExecutar(User $operador, User $alvo, ?array $grupos, ?array $permissoes): bool
    {
        if ($grupos !== null && ! $this->podeAlterarGrupoDoUsuario($operador, $alvo, $grupos)) {
            return false;
        }

        if ($permissoes === null) {
            return true;
        }

        // A confirmação do endpoint combinado confere grupos.atribuir; aqui falta conferir permissoes.atribuir.
        return $operador->can('permissoes.atribuir')
            && $this->podeAlterarPermissaoDoUsuario($operador, $alvo, $permissoes);
    }

    /**
     * Grava a alteração e o evento de auditoria na mesma transação.
     *
     * @param list<string>|null $grupos
     * @param list<string>|null $permissoes
     * @return array<string, mixed>
     */
    private function gravarAlteracao(string $acao, User $alvo, ?array $grupos, ?array $permissoes): array
    {
        $gruposAntes = $alvo->getGroups();
        $avulsasAntes = $alvo->getPermissions();

        if (! $this->banco->transBegin()) {
            throw new RuntimeException('Não foi possível iniciar a transação.');
        }

        try {
            $descartadas = [];
            if ($grupos !== null) {
                $descartadas = $this->syncGruposDoUsuario($alvo, $grupos);
            }
            if ($permissoes !== null) {
                $descartadas = array_merge($descartadas, $this->syncPermissoesDoUsuario($alvo, $permissoes));
            }

            $this->auditoria()->registrar([
                'modulo'        => 'permissoes',
                'acao'          => $acao,
                'entidade_tipo' => 'conta',
                'entidade_id'   => (string) $alvo->id,
                'descricao'     => $this->descreverAlteracao($gruposAntes, $avulsasAntes, $alvo, $descartadas),
                'resultado'     => 'concluida',
            ]);

            if ($this->banco->transStatus() === false || ! $this->banco->transCommit()) {
                throw new RuntimeException('Falha na transação.');
            }
        } catch (Throwable $erro) {
            $this->banco->transRollback();
            throw $erro;
        }

        return $this->sucessoDaAlteracao($alvo, $grupos !== null, $permissoes !== null, $descartadas);
    }

    /**
     * @param array<string, string> $descartadas
     * @return array<string, mixed>
     */
    private function sucessoDaAlteracao(User $alvo, bool $comGrupos, bool $comPermissoes, array $descartadas): array
    {
        $resultado = [
            'sucesso'  => true,
            'tipo'     => 'sucesso',
            'codigo'   => 'OPERACAO_REALIZADA',
            'mensagem' => 'Alteração salva com sucesso.',
        ];

        if ($comPermissoes) {
            $resultado['permissoes'] = $alvo->getPermissions();
        }
        if ($comGrupos) {
            $resultado['grupos'] = $alvo->getGroups();
        }
        if ($descartadas !== []) {
            $resultado['avulsas_descartadas'] = $descartadas;
            $resultado['mensagem'] = self::MENSAGEM_DESCARTE;
        }

        return $resultado;
    }

    /**
     * Descrição legível do antes e depois, só com identificadores de grupos e permissões.
     *
     * @param list<string>          $gruposAntes
     * @param list<string>          $avulsasAntes
     * @param array<string, string> $descartadas
     */
    private function descreverAlteracao(array $gruposAntes, array $avulsasAntes, User $alvo, array $descartadas): string
    {
        $descricao = 'Grupos alterados de ' . $this->listarParaTexto($gruposAntes)
            . ' para ' . $this->listarParaTexto($alvo->getGroups()) . '. '
            . 'Permissões avulsas alteradas de ' . $this->listarParaTexto($avulsasAntes)
            . ' para ' . $this->listarParaTexto($alvo->getPermissions()) . '.';

        if ($descartadas !== []) {
            $itens = [];
            foreach ($descartadas as $permissao => $grupo) {
                $itens[] = "$permissao (grupo $grupo)";
            }
            $descricao .= ' Avulsas descartadas por já pertencerem a um grupo: ' . implode(', ', $itens) . '.';
        }

        return $descricao;
    }

    /** @param list<string> $itens */
    private function listarParaTexto(array $itens): string
    {
        if ($itens === []) {
            return 'nenhum';
        }

        sort($itens);

        return implode(', ', $itens);
    }

    /** @return Resultado */
    private function falha(string $tipo, string $codigo, string $mensagem): array
    {
        return ['sucesso' => false, 'tipo' => $tipo, 'codigo' => $codigo, 'mensagem' => $mensagem];
    }

    private function confirmacao(): ConfirmacaoAdministrativaService
    {
        return $this->confirmacao ??= service('confirmacaoAdministrativaService');
    }

    private function auditoria(): AuditoriaService
    {
        return $this->auditoria ??= new AuditoriaService(new EventoAuditoriaModel($this->banco));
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
