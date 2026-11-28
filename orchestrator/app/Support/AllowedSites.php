<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

/**
 * Validación y normalización de la lista de sitios permitidos por agente
 * (per-agent-egress-allowlist, design D4): hostnames en minúsculas, sin
 * esquema/puerto/ruta, sin IPs literales ni hosts locales/internos,
 * deduplicados, ordenados y tope de 50 entradas.
 *
 * Los valores persistidos ya están normalizados; los de entrada pueden venir
 * como array o como texto multi-línea (una entrada por línea).
 *
 * `*` es el único wildcard aceptado y solo como única entrada: significa
 * «cualquier sitio» (no hay otra forma de conceder el acceso total).
 */
class AllowedSites
{
    public const MAX_SITES = 50;

    /**
     * Normaliza y valida la entrada cruda.
     *
     * @param  mixed  $input  Array de hostnames o texto multi-línea.
     * @return array{sites: list<string>, errors: list<string>} Sitios normalizados y mensajes de error legibles (en español).
     */
    public static function validate(mixed $input): array
    {
        $raw = is_array($input)
            ? $input
            : explode("\n", (string) $input);

        $sites = [];
        $errors = [];
        $wildcard = false;

        foreach ($raw as $entry) {
            $site = strtolower(trim((string) $entry));
            if ($site === '') {
                continue;
            }

            if ($site === '*') {
                $wildcard = true;

                continue;
            }

            if ($error = self::siteError($site)) {
                $errors[] = $error;

                continue;
            }

            $sites[] = $site;
        }

        $sites = array_values(array_unique($sites));
        sort($sites);

        if ($wildcard && $sites !== []) {
            $errors[] = '«*» no puede combinarse con otros sitios';
            $wildcard = false;
        }

        if ($wildcard) {
            $sites = ['*'];
        }

        if (count($sites) > self::MAX_SITES) {
            $errors[] = 'Máximo '.self::MAX_SITES.' sitios permitidos (tienes '.count($sites).')';
        }

        return [
            'sites' => $sites,
            'errors' => $errors,
        ];
    }

    /**
     * Igual que validate(), pero lanza ValidationException si hay errores
     * (formato de la API de agentes: 422 con errores legibles).
     *
     * @return list<string>
     *
     * @throws ValidationException
     */
    public static function assertValid(mixed $input): array
    {
        $result = self::validate($input);

        if ($result['errors'] !== []) {
            throw ValidationException::withMessages(['allowed_sites' => $result['errors']]);
        }

        return $result['sites'];
    }

    /**
     * Un mensaje de error (o null si el sitio es válido).
     */
    private static function siteError(string $site): ?string
    {
        if (filter_var($site, FILTER_VALIDATE_IP)) {
            return '«'.$site.'» es una IP literal; usa un hostname';
        }

        if (str_contains($site, ':')) {
            return '«'.$site.'» no es un hostname (sin esquema, puerto ni ruta)';
        }
        if (str_contains($site, '/')) {
            return '«'.$site.'» no es un hostname (sin ruta)';
        }
        if ($site === 'localhost' || str_ends_with($site, '.localhost')) {
            return '«'.$site.'» es un host local no permitido';
        }
        if ($site === 'host.docker.internal' || str_starts_with($site, 'taap-') || str_ends_with($site, '.internal')) {
            return '«'.$site.'» es un host interno no permitido';
        }

        if (! preg_match('/^(?=.{1,253}$)[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/', $site)) {
            return '«'.$site.'» no es un hostname válido (letras, dígitos y guiones; un punto por label)';
        }

        return null;
    }
}
