<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Shield\Models\UserModel;

/** Persiste o nome completo junto aos atributos da conta do Shield. */
class UsuarioAutenticacaoModel extends UserModel
{
    protected $validationRules = [
        'nome_completo' => 'required|min_length[3]|max_length[100]|regex_match[/^[\p{L}\s\.\'’\-]+$/u]',
    ];

    protected $validationMessages = [
        'nome_completo' => [
           'required'    => 'Informe seu nome.',
           'min_length'  => 'O nome deve ter pelo menos 3 caracteres.',
           'max_length'  => 'O nome deve ter no máximo 100 caracteres.',
           'regex_match' => 'O Nome contém caracteres inválidos. Utilize apenas letras, espaços e acentos.',
        ],
    ];

    protected $allowedFields = [
        'username',
        'nome_completo',
        'status',
        'status_message',
        'active',
        'last_active',
    ];
}
