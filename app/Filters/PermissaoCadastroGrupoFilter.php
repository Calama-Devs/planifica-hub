<?php

declare(strict_types=1);

namespace App\Filters;

use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\Shield\Filters\PermissionFilter;

class PermissaoCadastroGrupoFilter extends PermissionFilter
{
    protected function redirectToDeniedUrl(): RedirectResponse
    {
        service('permissaoService')->registrarRecusaDeAcessoAoCadastro();

        return parent::redirectToDeniedUrl();
    }
}
