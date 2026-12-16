<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Model;
use RuntimeException;

/**
 * Consulta de vínculos entre usuários e grupos na tabela do Shield (`auth_groups_users`).
 */
class GrupoUsuarioModel extends Model
{
    protected $table      = 'auth_groups_users';
    protected $primaryKey = 'id';
    protected $returnType = 'array';

    /** @param list<string> $gruposPermitidos */
    public function consultaUsuariosForaDosGrupos(array $gruposPermitidos): BaseBuilder
    {
        $consulta = $this->builder()->select('user_id');

        if ($gruposPermitidos !== []) {
            $consulta->whereNotIn('group', $gruposPermitidos);
        }

        return $consulta;
    }

    /**
     * Conta quantos usuários não removidos estão vinculados a cada grupo.
     *
     * @return array<string, int>
     */
    public function contarUsuariosPorGrupo(): array
    {
        if (! $this->db->tableExists('auth_groups_users') || ! $this->db->tableExists('users')) {
            throw new RuntimeException('As tabelas de vínculos de grupos não estão disponíveis.');
        }

        $linhas = $this->db->table('auth_groups_users agu')
            ->select('agu.group')
            ->select('COUNT(DISTINCT agu.user_id) AS total', false)
            ->join('users u', 'u.id = agu.user_id', 'inner')
            ->where('u.deleted_at', null)
            ->groupBy('agu.group')
            ->get()
            ->getResultArray();

        $contagens = [];

        foreach ($linhas as $linha) {
            $grupo             = (string) ($linha['group'] ?? '');
            $contagens[$grupo] = (int) ($linha['total'] ?? 0);
        }

        return $contagens;
    }

    /**
     * Lista usuários de cada grupo (membros diretos ou com permissão avulsa do grupo), sem duplicar por usuário.
     *
     * @param array<string, list<string>> $permissoesPorGrupo
     * @return array<string, list<array<string, mixed>>>
     */
    public function listarUsuariosPorGrupoEPermissoesAvulsas(array $permissoesPorGrupo): array
    {
        if (
            ! $this->db->tableExists('auth_groups_users')
            || ! $this->db->tableExists('auth_permissions_users')
            || ! $this->db->tableExists('users')
        ) {
            throw new RuntimeException('As tabelas de vínculos de grupos e permissões não estão disponíveis.');
        }

        // 1. Prepara um array vazio para cada grupo
        $resultado = [];
        foreach (array_keys($permissoesPorGrupo) as $grupo) {
            $resultado[$grupo] = [];
        }

        // 2. Busca todos os usuários que pertencem aos grupos
        $membros = $this->db->table('auth_groups_users agu')
            ->select('agu.group, u.id, u.username, u.nome_completo, u.active')
            ->join('users u', 'u.id = agu.user_id', 'inner')
            ->where('u.deleted_at', null)
            ->get()
            ->getResultArray();

        foreach ($membros as $membro) {
            $grupo  = $membro['group'];
            $userId = $membro['id'];

            if (! array_key_exists($grupo, $resultado)) {
                continue;
            }

            $resultado[$grupo][$userId] = [
                'id'                 => $userId,
                'username'           => $membro['username'],
                'nome_completo'      => $membro['nome_completo'],
                'active'             => $membro['active'],
                'no_grupo'           => true,
                'permissoes_avulsas' => [],
            ];
        }

        // 3. Junta todas as permissões dos grupos sem repetir
        $todasPermissoes = [];
        foreach ($permissoesPorGrupo as $permissoes) {
            foreach ($permissoes as $permissao) {
                $todasPermissoes[] = $permissao;
            }
        }
        $todasPermissoes = array_values(array_unique($todasPermissoes));

        // Se nenhum grupo tiver permissões, não precisa consultar permissões avulsas
        if ($todasPermissoes === []) {
            return array_map('array_values', $resultado);
        }

        // 4. Busca usuários que têm alguma permissão avulsa desses grupos
        $avulsas = $this->db->table('auth_permissions_users apu')
            ->select('apu.permission, u.id, u.username, u.nome_completo, u.active')
            ->join('users u', 'u.id = apu.user_id', 'inner')
            ->where('u.deleted_at', null)
            ->whereIn('apu.permission', $todasPermissoes)
            ->get()
            ->getResultArray();

        foreach ($avulsas as $linha) {
            $permissao = $linha['permission'];
            $userId    = $linha['id'];

            foreach ($permissoesPorGrupo as $grupo => $permissoesDoGrupo) {
                if (! in_array($permissao, $permissoesDoGrupo, true)) {
                    continue;
                }

                // Se o usuário ainda não está na lista desse grupo, adiciona como avulso
                if (! isset($resultado[$grupo][$userId])) {
                    $resultado[$grupo][$userId] = [
                        'id'                 => $userId,
                        'username'           => $linha['username'],
                        'nome_completo'      => $linha['nome_completo'],
                        'active'             => $linha['active'],
                        'no_grupo'           => false,
                        'permissoes_avulsas' => [],
                    ];
                }

                // Evita repetir a mesma permissão se vier duplicada
                if (! in_array($permissao, $resultado[$grupo][$userId]['permissoes_avulsas'], true)) {
                    $resultado[$grupo][$userId]['permissoes_avulsas'][] = $permissao;
                }
            }
        }

        // 5. Transforma os índices de ID em lista simples [0, 1, 2...] para virar array no JSON
        return array_map('array_values', $resultado);
    }

    public function listarUsuariosComGruposEPermissoes(): array
    {
        if (
            ! $this->db->tableExists('users')
            || ! $this->db->tableExists('auth_groups_users')
            || ! $this->db->tableExists('auth_permissions_users')
        ) {
            throw new RuntimeException('As tabelas de usuários, grupos e permissões não estão disponíveis.');
        }

        // 1. Busca todos os usuários não excluídos
        $usuarios = $this->db->table('users')
            ->select('id, username, nome_completo, active')
            ->where('deleted_at', null)
            ->orderBy('nome_completo', 'ASC')
            ->get()
            ->getResultArray();

        if ($usuarios === []) {
            return [];
        }

        $resultado = [];
        foreach ($usuarios as $usuario) {
            $userId = $usuario['id'];
            $resultado[$userId] = [
                'id'                 => $userId,
                'username'           => $usuario['username'],
                'nome_completo'      => $usuario['nome_completo'],
                'active'             => $usuario['active'],
                'grupos'             => [],
                'permissoes_avulsas' => [],
            ];
        }

        // 2. Anexa os grupos de cada usuário
        $linhasGrupos = $this->db->table('auth_groups_users')
            ->select('user_id, group')
            ->get()
            ->getResultArray();

        foreach ($linhasGrupos as $linha) {
            $userId = $linha['user_id'];
            if (! isset($resultado[$userId])) {
                continue;
            }
            $resultado[$userId]['grupos'][] = $linha['group'];
        }

        // 3. Anexa as permissões avulsas de cada usuário
        $linhasAvulsas = $this->db->table('auth_permissions_users')
            ->select('user_id, permission')
            ->get()
            ->getResultArray();

        foreach ($linhasAvulsas as $linha) {
            $userId = $linha['user_id'];
            if (! isset($resultado[$userId])) {
                continue;
            }
            $resultado[$userId]['permissoes_avulsas'][] = $linha['permission'];
        }

        return array_values($resultado);
    }
}
