<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\AuditoriaService;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Throwable;

/**
 * Tela de Auditoria: exibe os filtros e fornece a consulta paginada dos eventos em JSON.
 */
class AuditoriaController extends BaseController
{
    /** Parâmetros aceitos pela consulta; qualquer outro é ignorado. */
    private const REGRAS_CONSULTA = [
        'pagina'        => 'permit_empty|is_natural_no_zero|less_than_equal_to[999999]',
        'por_pagina'    => 'permit_empty|in_list[10,25,50,100]',
        'ordenar'       => 'permit_empty|in_list[data,usuario,modulo,entidade_tipo,acao,resultado]',
        'direcao'       => 'permit_empty|in_list[asc,desc]',
        'modulo'        => 'permit_empty|string|max_length[50]',
        'entidade_tipo' => 'permit_empty|string|max_length[50]',
        'acao'          => 'permit_empty|string|max_length[50]',
        'resultado'     => 'permit_empty|in_list[concluida,recusada,erro]',
        'usuario'       => 'permit_empty|string|max_length[120]',
        'descricao'     => 'permit_empty|string|max_length[255]',
        'data_inicial'  => 'permit_empty|valid_date[Y-m-d]',
        'data_final'    => 'permit_empty|valid_date[Y-m-d]',
    ];

    private AuditoriaService $auditoriaService;

    public function __construct()
    {
        $this->auditoriaService = service('auditoriaService');
    }

    public function index(): string|RedirectResponse
    {
        $opcoes = $this->auditoriaService->listarOpcoesFiltros(auth()->user());

        // A rota já exige a permissão; se o Service recusar, a tela reage como o filtro do Shield.
        if (($opcoes['sucesso'] ?? false) !== true) {
            return redirect()->to(config('Auth')->permissionDeniedRedirect())
                ->with('error', lang('Auth.notEnoughPrivilege'));
        }

        return view('auditoria/index', [
            'urlConsulta'          => url_to('auditoria.listar'),
            'opcoes'               => $opcoes['opcoes'] ?? [],
            'itensPorPagina'       => AuditoriaService::ITENS_POR_PAGINA,
            'itensPorPaginaPadrao' => AuditoriaService::ITENS_POR_PAGINA_PADRAO,
        ]);
    }

    /**
     * Endpoint JSON da tabela: filtros, ordenação e paginação feitos no servidor.
     */
    public function listar(): ResponseInterface
    {
        $entrada = [];
        foreach (array_keys(self::REGRAS_CONSULTA) as $campo) {
            $valor = $this->request->getGet($campo);
            if ($valor !== null && ! is_string($valor)) {
                return $this->erroValidacao('Parâmetros de consulta inválidos.');
            }
            $entrada[$campo] = trim((string) $valor);
        }

        if (! $this->validateData($entrada, self::REGRAS_CONSULTA)) {
            return $this->erroValidacao('Verifique os filtros informados.');
        }

        try {
            $validados = $this->validator->getValidated();
            $resultado = $this->auditoriaService->listarEventos(
                auth()->user(),
                $validados,
                (int) (($validados['pagina'] ?? '') ?: 1),
                (int) (($validados['por_pagina'] ?? '') ?: AuditoriaService::ITENS_POR_PAGINA_PADRAO),
                (string) (($validados['ordenar'] ?? '') ?: 'data'),
                (string) (($validados['direcao'] ?? '') ?: 'desc'),
            );
        } catch (Throwable $erro) {
            log_message('error', 'Falha ao consultar os eventos de auditoria ({tipo}).', ['tipo' => $erro::class]);

            return $this->response->setStatusCode(500)->setJSON([
                'sucesso'  => false,
                'tipo'     => 'inesperado',
                'codigo'   => 'AUDITORIA_CONSULTA_INDISPONIVEL',
                'mensagem' => 'Não foi possível carregar os registros de auditoria. Tente novamente.',
            ]);
        }

        if (! $resultado['sucesso']) {
            $status = $resultado['tipo'] === 'permissao' ? 403 : 422;

            return $this->response->setStatusCode($status)->setJSON($resultado);
        }

        return $this->response->setJSON($resultado);
    }

    private function erroValidacao(string $mensagem): ResponseInterface
    {
        return $this->response->setStatusCode(422)->setJSON([
            'sucesso'  => false,
            'tipo'     => 'validacao',
            'codigo'   => 'AUDITORIA_FILTROS_INVALIDOS',
            'mensagem' => $mensagem,
        ]);
    }
}
