<?php
declare(strict_types=1);

/**
 * PHP 8.1 compatibility.
 *
 * Provides array_is_list() on PHP versions below 8.1.
 * On PHP 8.1+, the native implementation is preserved.
 */
if (!function_exists('array_is_list')) {
    function array_is_list(array $array): bool
    {
        $expectedKey = 0;

        foreach ($array as $key => $_value) {
            if ($key !== $expectedKey) {
                return false;
            }

            $expectedKey++;
        }

        return true;
    }
}
