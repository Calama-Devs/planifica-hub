<?php

declare(strict_types=1);

namespace App\Controllers;

/**
 * Exibe a interface da página de Auditoria (integração de consulta prevista em entrega posterior).
 */
class AuditoriaController extends BaseController
{
    public function index(): string
    {
        return view('auditoria/index');
    }
}
