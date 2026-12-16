<?php

namespace Tests\Unit;

use Tests\TestCase;

/**
 * Localización (agent-resource-limits 4.4): las claves de límites
 * (agents.limits*) existen y son no vacías en es/en/eu — la paridad se
 * asume por diseño (los tres ficheros se tocan a la vez), esto evita
 * que una traducción quede a medias.
 */
class LocalizationKeysTest extends TestCase
{
    public function test_limits_keys_exist_in_all_locales(): void
    {
        $keys = [
            'limits',
            'limits_cpu',
            'limits_memory',
            'limits_hint',
            'limits_invalid_cpu',
            'limits_invalid_memory',
            'limits_saved',
        ];

        foreach (['es', 'en', 'eu'] as $locale) {
            $translations = require base_path("lang/{$locale}/agents.php");

            foreach ($keys as $key) {
                $this->assertArrayHasKey($key, $translations, "agents.{$key} falta en {$locale}");
                $this->assertNotSame('', trim((string) $translations[$key]), "agents.{$key} está vacío en {$locale}");
            }
        }
    }
}
