<?php

/**
 * Helper de assets do PlanIFica Hub.
 *
 * Centraliza o versionamento de arquivos estáticos contra cache do navegador.
 */

if (! function_exists('url_asset_versionado')) {
    /**
     * Retorna a URL de um asset de `public/` com o parâmetro de versão `?v=`.
     *
     * A versão é a data de modificação do arquivo (`filemtime()`): muda quando o
     * arquivo é alterado e se mantém quando não é, preservando o cache do navegador.
     * Se o arquivo não existir ou a data não puder ser lida, usa a versão padrão `1`.
     *
     * O retorno não é escapado: a view deve usar `esc(url_asset_versionado(...), 'attr')`.
     *
     * @param string $caminhoRelativo Caminho a partir de `public/`, ex.: `assets/css/custom.css`.
     */
    function url_asset_versionado(string $caminhoRelativo): string
    {
        $caminho       = ltrim($caminhoRelativo, '/');
        $caminhoFisico = FCPATH . $caminho;
        $versao        = '1';

        if (is_file($caminhoFisico)) {
            $modificadoEm = filemtime($caminhoFisico);

            if ($modificadoEm !== false) {
                $versao = (string) $modificadoEm;
            }
        }

        return base_url($caminho) . '?v=' . $versao;
    }
}
