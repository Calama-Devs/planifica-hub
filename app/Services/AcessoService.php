<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\GrupoUsuarioModel;
use CodeIgniter\Shield\Authentication\Authenticators\Session;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Models\UserIdentityModel;
use CodeIgniter\Shield\Models\UserModel;
use Config\Contas;

/**
 * Consulta de contas, catálogo de grupos e regras de escopo hierárquico.
 */
class AcessoService
{
    /** @var list<string> */
    private readonly array $hierarquiaGrupos;

    /** @param list<string>|null $hierarquiaGrupos Do menor para o maior nível de acesso. */
    public function __construct(?array $hierarquiaGrupos = null)
    {
        $this->hierarquiaGrupos = $hierarquiaGrupos ?? config(Contas::class)->hierarquiaGrupos;
    }

    /**
     * Lista contas com paginação, filtro de situação e busca no servidor (compatível com DataTables server-side).
     *
     * @return array{sucesso: false, tipo: 'permissao', codigo: string, mensagem: string}|array{
     *     sucesso: true,
     *     tipo: 'sucesso',
     *     codigo: string,
     *     mensagem: string,
     *     contas: list<array{
     *         id: int,
     *         rotulo: string,
     *         nome: string,
     *         username: string,
     *         email: string,
     *         grupos: list<string>,
     *         raw_grupos?: list<string>,
     *         ativo: bool
     *     }>,
     *     total: int,
     *     filtrados: int
     * }
     */
    public function listarContas(
        ?User $operador,
        int $inicio = 0,
        int $limite = 10,
        string $pesquisa = '',
        string $situacao = 'ativos',
    ): array {
        if (
            $operador === null || ! $operador->active || $operador->isBanned()
            || ! $operador->can('contas.consultar')
        ) {
            return [
                'sucesso'  => false,
                'tipo'     => 'permissao',
                'codigo'   => 'CONSULTA_CONTAS_NAO_AUTORIZADA',
                'mensagem' => 'Sem permissão para consultar contas.',
            ];
        }

        $inicio         = max(0, $inicio);
        $limite         = max(1, min($limite, 100));
        $pesquisa       = trim($pesquisa);
        $podeAdministrar = $operador->can('acessos.administrar');
        $modeloFiltrado = $this->criarConsultaPorSituacao($situacao);
        if (! $podeAdministrar) {
            $this->restringirAoEscopoDoOperador($modeloFiltrado, $operador);
        }
        $total = $modeloFiltrado->countAllResults(false);
        $this->filtrarContasPorPesquisa($modeloFiltrado, $pesquisa);

        $filtrados = $pesquisa === ''
            ? $total
            : $modeloFiltrado->countAllResults(false);

        $usuarios = $modeloFiltrado
            ->withIdentities()
            ->withGroups()
            ->orderBy('nome_completo', 'ASC')
            ->orderBy('username', 'ASC')
            ->findAll($limite, $inicio);

        $contas = [];

        foreach ($usuarios as $usuario) {
            if ($usuario instanceof User) {
                $contas[] = $this->resumirConta($usuario, $podeAdministrar);
            }
        }

        return [
            'sucesso'   => true,
            'tipo'      => 'sucesso',
            'codigo'    => 'CONSULTA_CONTAS_OK',
            'mensagem'  => 'Contas listadas com sucesso.',
            'contas'    => $contas,
            'total'     => $total,
            'filtrados' => $filtrados,
        ];
    }

    /**
     * Retorna o catálogo de grupos disponíveis e suas descrições.
     *
     * @return array<string, array{title: string, description: string}>
     */
    public function gruposDisponiveis(): array
    {
        $definidos = setting('AuthGroups.groups');

        return is_array($definidos) ? $definidos : [];
    }

    /**
     * Grupos desconhecidos não elevam o operador e protegem a conta alvo.
     *
     * @param list<string>|null $gruposOperador
     * @param list<string>|null $gruposAlvo
     */
    public function superaHierarquia(?array $gruposOperador, ?array $gruposAlvo): bool
    {
        return $this->obterMaiorNivel($gruposOperador ?? [], -1)
            > $this->obterMaiorNivel($gruposAlvo ?? [], count($this->hierarquiaGrupos));
    }

    /**
     * Retorna null quando o operador não tem nível conhecido na hierarquia.
     *
     * @param list<string> $gruposOperador
     *
     * @return list<string>|null
     */
    public function listarGruposAbaixoDoOperador(array $gruposOperador): ?array
    {
        $nivel = $this->obterMaiorNivel($gruposOperador, -1);

        return $nivel < 0 ? null : array_slice($this->hierarquiaGrupos, 0, $nivel);
    }

    /** @param list<string> $grupos */
    private function obterMaiorNivel(array $grupos, int $nivelDesconhecido): int
    {
        $maior = -1;
        foreach ($grupos as $grupo) {
            $nivel = array_search($grupo, $this->hierarquiaGrupos, true);
            $maior = max($maior, $nivel === false ? $nivelDesconhecido : $nivel);
        }

        return $maior;
    }

    /**
     * Filtra pela coluna canônica `users.active` do CodeIgniter Shield (1 = ativo, 0 = inativo),
     * adotada no PlanIFica Hub (ex.: RedefinirSenhaController e RedefinirSenhaService).
     */
    private function criarConsultaPorSituacao(string $situacao): UserModel
    {
        // Instância própria: evita acumular filtros e withX() do Shield entre consultas.
        $modelo = model(UserModel::class, false);

        if ($situacao === 'inativos') {
            $modelo->where('active', 0);
        } elseif ($situacao === 'ativos') {
            $modelo->where('active', 1);
        }

        return $modelo;
    }

    private function restringirAoEscopoDoOperador(UserModel $modelo, User $operador): void
    {
        $gruposPermitidos = $this->listarGruposAbaixoDoOperador($operador->getGroups());

        if ($gruposPermitidos === null) {
            $modelo->where('id', (int) $operador->id);

            return;
        }

        $foraDoEscopo = model(GrupoUsuarioModel::class, false)->consultaUsuariosForaDosGrupos($gruposPermitidos);

        $modelo->groupStart()
            ->where('id', (int) $operador->id)
            ->orWhereNotIn('id', $foraDoEscopo)
            ->groupEnd();
    }

    private function filtrarContasPorPesquisa(UserModel $modelo, string $pesquisa): void
    {
        if ($pesquisa === '') {
            return;
        }

        $escape   = $modelo->builder()->db()->likeEscapeChar;
        $pesquisa = str_replace([$escape, '%', '_'], [$escape . $escape, $escape . '%', $escape . '_'], $pesquisa);

        $identidades = model(UserIdentityModel::class, false)->builder()
            ->select('user_id')
            ->where('type', Session::ID_TYPE_EMAIL_PASSWORD)
            ->like('secret', $pesquisa, 'both', null, true);

        $modelo->groupStart()
            ->like('nome_completo', $pesquisa, 'both', null, true)
            ->orLike('username', $pesquisa, 'both', null, true)
            ->orWhereIn('id', $identidades)
            ->groupEnd();
    }

    /**
     * @param list<string> $grupos
     *
     * @return list<string>
     */
    private function titulosDosGrupos(array $grupos): array
    {
        $definidos = $this->gruposDisponiveis();

        return array_values(array_map(
            static fn (string $grupo): string => (string) ($definidos[$grupo]['title'] ?? $grupo),
            $grupos,
        ));
    }

    /**
     * @return array{
     *     id: int,
     *     rotulo: string,
     *     nome: string,
     *     username: string,
     *     email: string,
     *     grupos: list<string>,
     *     raw_grupos?: list<string>,
     *     ativo: bool
     * }
     */
    private function resumirConta(User $conta, bool $podeAdministrar): array
    {
        $rawGrupos = array_values($conta->getGroups() ?? []);

        $resumo = [
            'id'         => (int) $conta->id,
            'rotulo'     => $this->rotular($conta),
            'nome'       => $this->obterNome($conta),
            'username'   => (string) $conta->username,
            'email'      => (string) $conta->email,
            'grupos'     => $this->titulosDosGrupos($rawGrupos),
            'ativo'      => (bool) $conta->active,
        ];

        if ($podeAdministrar) {
            $resumo['raw_grupos'] = $rawGrupos;
        }

        return $resumo;
    }

    /**
     * Nome informado no cadastro (ou alterado depois no Meu Perfil ou pela administração), o mesmo exibido
     * no perfil e no cabeçalho. Contas antigas sem esse campo usam o username; o e-mail nunca substitui o nome.
     */
    private function obterNome(User $conta): string
    {
        $nome = trim((string) $conta->nome_completo);

        return $nome !== '' ? $nome : trim((string) $conta->username);
    }

    private function rotular(User $conta): string
    {
        $nome = $this->obterNome($conta);

        return $nome !== '' ? $nome : 'Conta ' . $conta->id;
    }
}
