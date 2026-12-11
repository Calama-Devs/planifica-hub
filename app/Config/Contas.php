<?php

declare(strict_types=1);

namespace Config;

use CodeIgniter\Config\BaseConfig;

/** Configurações da administração de contas de usuário. */
class Contas extends BaseConfig
{
    /** @var list<string> Grupos do menor para o maior nível de acesso, configuráveis por índice no .env. */
    public array $hierarquiaGrupos = ['user', 'beta', 'developer', 'admin', 'superadmin'];

    /** Prazo, em segundos, para confirmar o novo endereço. */
    public int $prazoConfirmacaoEmailSegundos = 86400;
}
