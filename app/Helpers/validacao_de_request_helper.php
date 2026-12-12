<?php

/**
 * Helper de validação de request do Planifica
 *
 * Fornece funçoes auxiliares para usar os dados recebidos por requests POST etc..
 *
 */

if (! function_exists('if_null_return_empty')) {
    /**
     * @return array
     */
    function if_null_return_empty(mixed $value)
    {
        return is_array($value ?? null) ? $value : [];
    }
}

if (! function_exists('is_array_or_null')) {

    /**
     * @return bool
     */
    function is_array_or_null(mixed $value)
    {
        if (! is_array($value) && $value !== null) {
            return false;
        }
        return true;
    }
}
