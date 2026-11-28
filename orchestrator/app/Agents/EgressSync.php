<?php

namespace App\Agents;

use App\Models\Agent;
use App\Models\ModelProvider;
use App\Support\DockerClient;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * Sincroniza el fragmento de ACLs del proxy squid (design D5/D3):
 *   - taap_agents:   todas las IPs de agentes (activos o no; inofensivo)
 *   - model_hosts:   hosts de los endpoints de los providers de modelo
 *   - por agente:    ACL + reglas http_access para los sitios permitidos
 *                    (solo si internet_enabled: apagado => la lista se ignora)
 *
 * La puerta maestra internet_enabled gatea la lista de sitios por agente
 * (per-agent-egress-allowlist):
 *   - apagado          -> ningun sitio extra (solo hosts de modelo)
 *   - encendido + vacio -> ningun sitio extra
 *   - ["*"]            -> cualquier sitio
 *   - lista            -> solo esos sitios (+ hosts de modelo)
 *
 * Escribe el fichero en el volumen compartido y `squid -k reconfigure`.
 */
class EgressSync
{
    public function __construct(
        protected DockerClient $docker,
    ) {}

    protected function aclFile(): string
    {
        return (string) config('taap.egress_acl_file', '/var/lib/taap/squid/taap-acl.conf');
    }

    public function sync(): void
    {
        // Agentes con IP fija: sin ella no podemos generar reglas por IP.
        $agents = Agent::where('ip', '!=', '')->orderBy('id')->get();

        $lines = [];

        $allIps = $agents->pluck('ip')->all();
        $lines[] = count($allIps) > 0
            ? 'acl taap_agents src '.implode(' ', $allIps)
            : 'acl taap_agents src 127.0.0.1';

        $lines[] = $this->modelHostsLines();

        foreach ($agents as $agent) {
            $lines = array_merge($lines, $this->agentLines($agent));
        }

        try {
            $aclFile = $this->aclFile();
            File::ensureDirectoryExists(dirname($aclFile));
            File::put($aclFile, implode("\n", $lines)."\n");
        } catch (\Throwable $e) {
            Log::warning('egress-sync: no se pudo escribir el fragmento ACL: '.$e->getMessage());

            return;
        }

        try {
            $this->docker->exec('taap-egress', ['squid', '-k', 'reconfigure'])->run();
        } catch (\Throwable $e) {
            Log::warning("egress-sync: reconfigure sin efecto (¿egress fuera?): {$e->getMessage()}");
        }
    }

    /**
     * ACLs y reglas de acceso para el allowlist de sitios de un agente.
     *
     * @return list<string>
     */
    protected function agentLines(Agent $agent): array
    {
        if (! $agent->internet_enabled) {
            return []; // puerta maestra cerrada: la lista se ignora
        }

        $sites = $agent->allowedSites();
        if ($sites === []) {
            return [];
        }

        $id = $agent->id;
        $lines = [
            'acl agent_'.$id.' src '.$agent->ip,
        ];

        if ($sites === ['*']) {
            // Cualquier sitio: 1 regla en vez de ACLs por host.
            $lines[] = 'http_access allow agent_'.$id;

            return $lines;
        }

        $escaped = array_map(fn (string $s) => preg_quote($s, '/'), $sites);
        $lines[] = 'acl agent_'.$id.'_sites_url url_regex ^https?://('.implode('|', $escaped).')([:]\\d+)?($|/)';
        $lines[] = 'acl agent_'.$id.'_sites_dns dstdomain '.implode(' ', array_map(fn (string $s) => '.'.$s, $sites));
        // http normal (url_regex) y HTTPS vía CONNECT (dstdomain: squid no
        // aplica url_regex a CONNECT).
        $lines[] = 'http_access allow agent_'.$id.' agent_'.$id.'_sites_url';
        $lines[] = 'http_access allow agent_'.$id.' agent_'.$id.'_sites_dns connect_m';

        return $lines;
    }

    protected function modelHostsLines(): string
    {
        $hosts = [];

        // Model Proxy del orquestador: por donde todos los agentes llaman
        // a sus modelos (la clave real nunca sale de aqui).
        $hosts[] = parse_url((string) config('taap.proxy.internal_url'), PHP_URL_HOST) ?: '';
        $hosts[] = parse_url((string) config('taap.agents.orchestrator_url'), PHP_URL_HOST) ?: '';
        $hosts[] = '127.0.0.1';
        $hosts[] = 'localhost';

        foreach (ModelProvider::all() as $provider) {
            $hosts[] = (string) parse_url($provider->base_url, PHP_URL_HOST);
        }

        $lines = [];
        foreach (array_unique(array_filter($hosts)) as $host) {
            // URL absoluta (http://host:8010/...) para peticiones normales
            $lines[] = 'acl model_hosts_url url_regex ^https?://'.preg_quote($host, '/').'([:]\\d+)?($|/)';
            // Taneos CONNECT (https): squid no aplica url_regex a CONNECT;
            // dstdomain cubre el dominio (exacto o subdominios)
            $lines[] = 'acl model_hosts_dns dstdomain .'.$host;
        }
        // centinela: nada mas
        $lines[] = 'acl model_hosts_url url_regex ^.!';

        return implode("\n", $lines);
    }
}
