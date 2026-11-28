<?php

namespace Tests\Unit;

use App\Support\AllowedSites;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Validacion de la lista de sitios permitidos por agente
 * (per-agent-egress-allowlist, design D4): minúsculas, dedupe y orden son
 * la garantia de normalizacion que EgressSync espera; los errores legibles
 * afirman el rechazo de esquemas, IPs y hosts internos.
 */
final class AllowedSitesTest extends TestCase
{
    public function test_valid_sites_are_normalized(): void
    {
        $result = AllowedSites::validate(['  Example.COM  ', 'github.com', 'example.com']);

        $this->assertSame([], $result['errors']);
        $this->assertSame(['example.com', 'github.com'], $result['sites']);
    }

    public function test_accepts_textarea_input(): void
    {
        $result = AllowedSites::validate("example.com\n\ngithub.com\n  \ndocs.com\n");

        $this->assertSame([], $result['errors']);
        $this->assertSame(['docs.com', 'example.com', 'github.com'], $result['sites']);
    }

    public function test_wildcard_alone_is_allowed(): void
    {
        $result = AllowedSites::validate(['*']);

        $this->assertSame([], $result['errors']);
        $this->assertSame(['*'], $result['sites']);
    }

    public function test_wildcard_with_other_sites_is_rejected(): void
    {
        $result = AllowedSites::validate(['*', 'example.com']);

        $this->assertNotEmpty($result['errors']);
        $this->assertSame(['example.com'], $result['sites']);
    }

    public function test_rejects_scheme_port_and_path(): void
    {
        $result = AllowedSites::validate([
            'https://example.com/path',
            'example.com:443',
            'example.com/path',
        ]);

        $this->assertCount(3, $result['errors']);
        $this->assertSame([], $result['sites']);
    }

    public function test_rejects_ip_literals(): void
    {
        $result = AllowedSites::validate(['127.0.0.1', '::1']);

        $this->assertCount(2, $result['errors']);
        $this->assertSame([], $result['sites']);
    }

    public function test_numeric_labels_are_valid_hostnames(): void
    {
        // '999.999.0.1' no es una IP válida, pero es un hostname sintáctico
        // válido (labels numéricos): la validación de formato no puede
        // distinguirlo de un nombre de host real, así que se acepta.
        $result = AllowedSites::validate(['999.999.0.1']);

        $this->assertSame([], $result['errors']);
        $this->assertSame(['999.999.0.1'], $result['sites']);
    }

    public function test_rejects_localhost_and_internal_hosts(): void
    {
        $result = AllowedSites::validate([
            'localhost',
            'foo.localhost',
            'host.docker.internal',
            'taap-orchestrator',
            'taap-egress',
            'db.internal',
        ]);

        $this->assertCount(6, $result['errors']);
        $this->assertSame([], $result['sites']);
    }

    public function test_rejects_malformed_hostnames(): void
    {
        $result = AllowedSites::validate([
            'not a host',
            '-bad.com',
            'bad-.com',
            'a..b.com',
            'example.com.',
        ]);

        $this->assertCount(5, $result['errors']);
        $this->assertSame([], $result['sites']);
    }

    public function test_rejects_too_many_sites(): void
    {
        $input = [];
        for ($i = 0; $i < AllowedSites::MAX_SITES + 1; $i++) {
            $input[] = "host{$i}.example.com";
        }

        $result = AllowedSites::validate($input);

        $this->assertCount(1, $result['errors']);
        $this->assertSame(AllowedSites::MAX_SITES + 1, count($result['sites']));
    }

    public function test_empty_input_is_valid(): void
    {
        $result = AllowedSites::validate([]);
        $this->assertSame([], $result['errors']);
        $this->assertSame([], $result['sites']);

        $result = AllowedSites::validate('');
        $this->assertSame([], $result['errors']);
        $this->assertSame([], $result['sites']);
    }

    public function test_assert_valid_throws_for_errors(): void
    {
        $this->expectException(ValidationException::class);
        AllowedSites::assertValid(['https://example.com']);
    }
}
