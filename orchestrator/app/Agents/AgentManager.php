<?php

namespace App\Agents;

use App\Enums\AgentRuntime;
use App\Enums\AgentStatus;
use App\Models\Agent;
use App\Models\AgentToken;
use App\Models\User;
use App\Support\DockerClient;
use App\Support\DockerException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * Ciclo de vida de agentes (spec agent-lifecycle). Traduce operaciones de
 * nivel de dominio a operaciones Docker y mantiene la base de datos
 * coherente con el estado real.
 *
 * Un agente = un contenedor de larga vida:
 *   - volúmenes: bind mounts bajo /var/lib/taap/agents/<id>/ (data, workspace, config)
 *   - redes: taap-internal SIEMPRE (IP fija); taap-egress solo si internet_enabled
 *   - restart: unless-stopped (24/7; un "stop" de usuario no se re-arranca)
 *   - etiqueta taap.agent=<id> para la reconciliacion
 */
class AgentManager
{
    public function __construct(
        protected DockerClient $docker,
        protected ConfigRenderer $config,
    ) {}

    /* ================= provision ================= */

    /** Puerto API a publicar (solo modo test; null en produccion). */
    protected function testApiPort(Agent $agent): ?int
    {
        if (! config('taap.agents.test_api_publish', false)) {
            return null;
        }

        return $agent->runtime?->registry()['api_port'] ?? null;
    }

    /**
     * Crea TODO lo que el agente necesita: directorios, token, config
     * renderizada, contenedor y arranque. Idempotente (re-provisiona lo que
     * falte). Devuelve el agente actualizado.
     */
    public function provision(Agent $agent): Agent
    {
        $agent->container_name ??= $agent->defaultContainerName();

        // 1. IP fija en taap-internal (la pide el contenedor; el ACL del
        //    proxy squid la lista cuando sea necesario)
        if (empty($agent->ip)) {
            // La DB es la fuente de verdad de las reservas (D2): un
            // contenedor Created no aparece en la red, pero su IP ya no
            // es libre para otro agente.
            $reserved = array_values(Agent::whereKeyNot($agent->id)
                ->whereNotNull('ip')
                ->pluck('ip')
                ->map(fn ($ip) => (string) $ip)
                ->all());
            $agent->ip = $this->docker->allocateIp(
                (string) config('taap.agents.network_internal'),
                $reserved,
            );
        }

        // 2. Token del agente (Model Proxy + MCP bridge) - se guarda ANTES
        //    del agent (hasOne: no serializar la relacion en la fila)
        if (! $agent->token()->exists()) {
            AgentToken::issueFor($agent)->save();
        }

        // 3. Config nativa renderizada en el area persistente del agente
        $mounts = $this->config->render($agent);

        // 4. Contenedor (re-creacion limpia: los mounts son inmutables
        //    despues del create, asi que cualquier cambio pasa por aca)
        $name = $agent->container_name;
        $spec = $this->specFor($agent, $mounts);

        if (! $this->docker->imageExists($agent->image)) {
            $this->docker->imagePull($agent->image);
        }

        // Primero el estado (el reconcile del bridge respeta `starting`)
        $agent->status = AgentStatus::Starting;
        $agent->started_at = now();
        $agent->save();

        $this->recreateContainer($agent, $spec);

        // Paridad con start()/stop() (spec agent-lifecycle): los clientes
        // ven la transición starting sin recargar (badge de index/detalle).
        app(EventSink::class)->dispatch($agent, AgentEvent::statusChange(AgentStatus::Starting->value));

        // Puerto publicado en modo test (el adapter lo usa como base URL).
        if ($port = $this->testApiPort($agent)) {
            $published = $this->docker->publishedPort($name, $port);
            if ($published !== null) {
                $config = $agent->config ?? [];
                $config['api_test_port'] = $published;
                $agent->config = $config;
                $agent->save();
            }
        }

        // Sincroniza el ACL de egress (el proxy decide por IP)
        app(EgressSync::class)->sync();

        Log::info("Agente {$agent->id} provisionado: {$name} ({$agent->ip})");

        return $agent;
    }

    /**
     * Spec del contenedor a partir del estado actual (redes, env, mounts
     * ya renderizados). La creacion es siempre "recreate": stop + rm +
     * create + start (los mounts son fijos desde el create).
     *
     * @param  list<string>  $mounts
     * @return array{agent_id: int, image: string, name: string, networks: list<array{name: string, ip?: ?string}>, volumes?: list<string>, env?: array<string, string>, restart?: ?string, labels?: array<string, string>, cmd?: list<string>, openStdin?: bool, tty?: bool, readonly?: bool, tmpfs?: list<string>, ports?: list<string>, extraHosts?: list<string>, cpu?: float|int|null, memory?: string|null}
     */
    protected function specFor(Agent $agent, array $mounts): array
    {
        $name = $agent->container_name;
        // Solo taap-internal (sin default route): los agentes NO tienen
        // ruta NAT a Internet; toda salida pasa por el proxy squid (la
        // allowlist por agente se evalúa en el proxy por IP del agente).
        // La red taap-egress (NAT bridge) solo serve al orquestador/cola,
        // nunca al agente (agent-egress-enforcement).
        $networks = [[
            'name' => (string) config('taap.agents.network_internal'),
            'ip' => $agent->ip,
        ]];

        return [
            'agent_id' => $agent->id,
            'name' => $name,
            'image' => $agent->image,
            'networks' => $networks,
            'volumes' => $mounts,
            'env' => $this->containerEnv($agent),
            'restart' => $agent->auto_restart ? 'unless-stopped' : 'no',
            // Límites de recursos (agent-resource-limits): null = sin límite.
            'cpu' => $agent->cpu,
            'memory' => $agent->memory,
            // Solo en tests de integracion: el adapter llama a la API del
            // agente por HTTP y phpunit corre en el HOST (fuera de la red
            // taap-internal de la VM): se publica 4096 en 127.0.0.1:0
            // (localhost del host; sin exposicion externa).
            'ports' => $this->testApiPort($agent) !== null
                ? ['127.0.0.1:0:'.$this->testApiPort($agent)]
                : [],
            'openStdin' => true,
            'tty' => false,
            // Endurecimiento: rootfs en solo lectura donde el runtime lo
            // permita. Lo que necesite escribir va a binds (config/data/
            // workspace) o tmpfs (/tmp; /rpc: FIFOs del puente TAAP).
            // Excepcion: la imagen de Hermes usa s6-linux-init, cuyo stage0
            // necesita rootfs escribible (no viable en solo lectura).
            'readonly' => $agent->runtime !== AgentRuntime::Hermes,
            'tmpfs' => $agent->runtime === AgentRuntime::Hermes
                ? ['/tmp:size=64m,mode=1777', '/rpc:size=8m,mode=1777']
                : ['/tmp:size=64m,mode=1777', '/rpc:size=8m,mode=1777'],
            'labels' => [
                'taap.runtime' => $agent->runtime->value,
                'taap.owner' => (string) $agent->owner_id,
                'taap.instance' => (string) config('taap.instance', 'default'),
                // Agrupación en la vista de contenedores de Docker Desktop:
                // los agentes aparecen bajo la carpeta propia `taap-agents`
                // (separados de la clave `taap` de la pila). El filtro del
                // Makefile (`com.docker.compose.project=taap-agents`)
                // selecciona exactamente ese lote.
                'com.docker.compose.project' => 'taap-agents',
                'com.docker.compose.service' => 'agent',
            ],
            // host.docker.internal (ruta al host) SOLO como opt-in de
            // desarrollo local (TAAP_HOST_GATEWAY): no es el default en
            // producción; todo el tráfico externo pasa por squid.
            'extraHosts' => config('taap.agents.host_gateway', false)
                ? ['host.docker.internal:host-gateway']
                : [],
        ];
    }

    /**
     * stop + rm + create + start con la spec dada. La sesion NO se pierde:
     * vive en el volumen de datos (bind) y el id de sesion es estable.
     *
     * @param  array{agent_id: int, image: string, name: string, networks: list<array{name: string, ip?: ?string}>, volumes?: list<string>, env?: array<string, string>, restart?: ?string, labels?: array<string, string>, cmd?: list<string>, openStdin?: bool, tty?: bool, readonly?: bool, tmpfs?: list<string>, ports?: list<string>, extraHosts?: list<string>, cpu?: float|int|null, memory?: string|null}  $spec
     */
    protected function recreateContainer(Agent $agent, array $spec): void
    {
        $name = $agent->container_name;
        if ($this->docker->status($name) !== null) {
            try {
                $this->docker->stop($name);
            } catch (DockerException $e) {
                Log::warning("recreate: stop {$name}: {$e->getMessage()}");
            }
            $this->docker->remove($name);
        }

        $agent->container_id = $this->docker->createContainer($spec);
        $agent->container_name = $name;
        $agent->save();
        $this->docker->start($name);
    }

    /**
     * @return array<string, string>
     */
    protected function containerEnv(Agent $agent): array
    {
        $env = [
            'TAAP_AGENT_ID' => (string) $agent->id,
            'TAAP_ORCHESTRATOR' => config('taap.proxy.internal_url', 'http://taap-orchestrator:8000'),
        ];

        // La imagen node:24 trae http_proxy=none; undici lo parsea con
        // new URL() y falla ('none' no es URL). Lo sobreescribimos siempre.
        //
        // El trafico de todos los agentes (con o sin Internet) pasa por el
        // proxy squid con allowlist (design.md D5): un comando inyectado no
        // sale de la allowlist aunque el agente tenga Internet. La red NAT
        // (taap-egress) solo se adjunta si internet_enabled: los agentes sin
        // Internet no tienen ruta de salida aparte del proxy.
        //
        // host.docker.internal y taap-orchestrator van SIEMPRE en no_proxy:
        // el Model Proxy y el bridge son servicios internos (no Internet) y
        // llaman directo; solo el resto de trafico pasa por squid.
        $noProxy = 'localhost,127.0.0.1,taap-orchestrator';
        if (config('taap.agents.host_gateway', false)) {
            $noProxy .= ',host.docker.internal';
        }
        $env['no_proxy'] = $noProxy;
        $env['NO_PROXY'] = $noProxy;

        $proxy = (string) config('taap.agents.egress_proxy');
        $env['PROXY_URL'] = $proxy;
        $env['http_proxy'] = $proxy;
        $env['https_proxy'] = $proxy;
        $env['HTTP_PROXY'] = $proxy;
        $env['HTTPS_PROXY'] = $proxy;

        return $env;
    }

    /* ================= operaciones ================= */

    public function start(Agent $agent): Agent
    {
        if (! $agent->container_name || $this->docker->status($agent->container_name) === null) {
            // Sin contenedor (o eliminado): (re)provisionar
            return $this->provision($agent);
        }

        $agent->status = AgentStatus::Starting;
        $agent->started_at = now();
        $agent->save();
        $this->docker->start($agent->container_name);

        // Paridad con stop() (spec agent-lifecycle): el sistema produce la
        // transición, así que la notifica por el canal. EventSink::setStatus
        // no la re-emitirá (el estado ya es el que el evento declara):
        // una sola fila/broadcast por arranque. El bridge la cerrará con
        // ready->idle cuando el runtime responda.
        app(EventSink::class)->dispatch($agent, AgentEvent::statusChange(AgentStatus::Starting->value));

        return $agent;
    }

    public function stop(Agent $agent): Agent
    {
        if ($agent->container_name) {
            try {
                $this->docker->stop($agent->container_name);
            } catch (DockerException $e) {
                Log::warning("stop: {$e->getMessage()}");
            }
        }

        // Las aprobaciones colgadas se quedan sin efecto (el contenedor
        // ya no esta): se resuelven para que la web no remonte la tarjeta.
        app(EventSink::class)->resolvePendingApprovals($agent, 'agent-stopped');

        $agent->status = AgentStatus::Stopped;
        $agent->save();

        app(EventSink::class)->dispatch($agent, AgentEvent::statusChange(AgentStatus::Stopped->value));

        return $agent;
    }

    public function restart(Agent $agent): Agent
    {
        // Re-renderiza la config nativa: los cambios de modelo/MCP se aplican
        // al reiniciar sin recrear el contenedor.
        $this->config->render($agent);
        // C2 (spike 1.1): destinos que dejaron de montarse se eliminan si
        // estan vacios (ANTES de la recreacion: los mounts viejos del
        // contenedor son la fuente de los "antes montados").
        $this->pruneUnmountedFsDestinations($agent);

        if ($agent->container_name && $this->docker->status($agent->container_name) !== null) {
            // Los bind mounts son inmutables despues del create (6.5): si el
            // set cambio (carpetas del FS añadidas/quitadas/cambio de modo),
            // `docker restart` no basta: se recrea el contenedor. La sesion
            // vive en el volumen y se reanuda con --session-id.
            if ($this->needsMountRecreate($agent)) {
                $this->recreateContainer($agent, $this->specFor($agent, $this->config->render($agent)));
                Log::info("Agente {$agent->id} recreado: cambiaron los mounts, la política de restart o los límites");
            } else {
                $this->docker->restart($agent->container_name);
            }
        } else {
            return $this->start($agent);
        }

        $agent->status = AgentStatus::Starting;
        $agent->save();

        // Paridad con start()/stop(): la transición es visible en el canal
        // (web e iOS ven el badge «starting» en vivo) y las aprobaciones
        // colgadas (turno que muere) se resuelven para que la web no
        // remonte la tarjeta fantasma.
        app(EventSink::class)->resolvePendingApprovals($agent, 'agent-restarted');
        app(EventSink::class)->dispatch($agent->refresh(), AgentEvent::statusChange(AgentStatus::Starting->value));

        return $agent;
    }

    /**
     * Convierte una cadena de memoria en bytes tal y como lo resuelve el
     * CLI de Docker (unidades binarias: 1k = 1024, 1m = 1024², 1g = 1024³).
     */
    protected function memoryBytes(string $memory): int
    {
        if (preg_match('/^(\d+(?:\.\d+)?)([a-z]*)$/i', trim($memory), $m) !== 1) {
            return 0;
        }

        $units = [
            'b' => 1,
            'k' => 1024, 'kb' => 1024, 'kib' => 1024,
            'm' => 1024 * 1024, 'mb' => 1024 * 1024, 'mib' => 1024 * 1024,
            'g' => 1024 * 1024 * 1024, 'gb' => 1024 * 1024 * 1024, 'gib' => 1024 * 1024 * 1024,
            't' => 1024 * 1024 * 1024 * 1024, 'tb' => 1024 * 1024 * 1024 * 1024, 'tib' => 1024 * 1024 * 1024 * 1024,
        ];
        $unit = strtolower($m[2]);
        $multiplier = $units[$unit] ?? 0;

        return (int) round((float) $m[1] * $multiplier);
    }

    /**
     * ¿El contenedor actual tiene otros mounts que los de la config
     * renderizada, difiere su política de restart, o difieren sus límites
     * de recursos (CPU/memoria) respecto a la spec? (comparación; orden
     * ignorado). Publico para el dry-run del comando de reprovision (8.1).
     */
    public function needsMountRecreate(Agent $agent): bool
    {
        if (! $agent->container_name || $this->docker->status($agent->container_name) === null) {
            return true;
        }

        $rendered = collect($this->config->render($agent))
            ->map(fn (string $v) => $this->mountKey($v))
            ->sort()->values()->all();

        $current = collect($this->docker->mounts($agent->container_name))
            ->map(fn (array $m) => ($m['rw'] ? 'rw' : 'ro').'|'.$m['dest'].'|'.(realpath($m['source']) ?: $m['source']))
            ->sort()->values()->all();

        if ($rendered !== $current) {
            return true;
        }

        // Política de restart (auto_restart): spec inmutable post-create.
        // Si la política no se puede inspeccionar (null), no recreamos —
        // el restart normal basta y vuelve a confiar mounts para la decisión.
        $expectedRestart = $agent->auto_restart ? 'unless-stopped' : 'no';
        $currentRestart = $this->docker->restartPolicy($agent->container_name);

        // Política de restart: si no se puede inspeccionar, no recreamos.
        if ($currentRestart !== null && $currentRestart !== $expectedRestart) {
            return true;
        }

        // Límites de recursos: null = sin límite (Docker: 0 / 0 B). Si la
        // inspección falla, no recreamos (degradación segura: el valor se
        // mantiene en la DB; el próximo restart explícito decide).
        $expectedCpu = $agent->cpu !== null ? (int) round($agent->cpu * 1e9) : 0;
        $expectedMemory = $agent->memory !== null ? $this->memoryBytes($agent->memory) : 0;

        $currentLimits = $this->docker->resourceLimits($agent->container_name);
        if ($currentLimits === null) {
            return false;
        }

        if (abs($currentLimits['nanoCpus'] - $expectedCpu) > 1_000_000) { // tolerancia de redondeo
            return true;
        }
        if ($currentLimits['memory'] !== $expectedMemory) {
            return true;
        }

        return false;
    }

    /** Clave comparable de una linea `-v host:dest[:modo]`. */
    protected function mountKey(string $volume): string
    {
        $parts = explode(':', $volume);
        $mode = count($parts) > 2 && end($parts) === 'ro' ? 'ro' : 'rw';
        $dest = $parts[1] ?? '';
        $source = $parts[0] ?? '';

        return $mode.'|'.$dest.'|'.(realpath($source) ?: $source);
    }

    /**
     * C2 (spike 1.1): un destino del FS que deja de montarse se elimina si
     * esta vacio (el esqueleto C1 lo pre-creo; no tiene contenido propio).
     * Si lleva ficheros, se queda en el arbol: desmontado, no perdido.
     */
    protected function pruneUnmountedFsDestinations(Agent $agent): void
    {
        $fsBase = rtrim((string) (config('taap.fs.fs_host_base') ?: config('taap.fs.fs_base')), '/');
        if ($fsBase === '' || ! $agent->container_name) {
            return;
        }
        if ($this->docker->status($agent->container_name) === null) {
            return;
        }

        // Los destinos "nuevos" segun la config ya renderizada
        $kept = $agent->fsMounts()->exposed()->get()
            ->map(fn ($m) => '/fs'.$this->config->canonicalPath((string) $m->path))
            ->all();

        foreach ($this->docker->mounts($agent->container_name) as $m) {
            $dest = (string) $m['dest'];
            // La arena es /fs exacto; solo interesan los destinos expuestos
            if (! str_starts_with($dest, '/fs/')) {
                continue;
            }
            if (in_array($dest, $kept, true)) {
                continue;
            }
            $host = $fsBase.substr($dest, 3);
            if (is_dir($host) && count((array) scandir($host)) <= 2) {
                if (@rmdir($host)) {
                    Log::info("FS: destino desmontado y vacio eliminado: {$host}");
                }
            }
        }
    }

    /**
     * Elimina el agente: contenedor, area persistente, token. (La fila la
     * borra el controlador - soft delete - junto con lo que en cascade toca.)
     */
    public function terminate(Agent $agent): void
    {
        if ($agent->container_name) {
            $this->docker->remove($agent->container_name);
        }

        // Volcar los logs breves antes de borrar todo
        if ($agent->container_name) {
            $this->docker->logs($agent->container_name, 50);
        }

        $dir = $this->config->dir($agent);
        if (is_dir($dir)) {
            File::deleteDirectory($dir);
        }

        $agent->token?->delete();
        app(EgressSync::class)->sync();

        Log::info("Agente {$agent->id} terminado");
    }

    /* ================= reconciliacion (24/7) ================= */

    /**
     * Alinea DB <-> Docker. Se llama por scheduler (minuto) y al arrancar
     * el bridge: detecta contenedores muertos/zombies y estados huérfanos.
     */
    public function reconcile(): void
    {
        $managed = collect($this->docker->managedContainers())
            ->keyBy(fn (array $c) => $c['agent'] !== null ? (int) $c['agent'] : -1);

        // 1. Agentes de la DB
        foreach (Agent::with('token')->get() as $agent) {
            $container = $managed->get($agent->id);
            $state = $container['state'] ?? null;

            if ($agent->status === AgentStatus::Stopped) {
                // El usuario lo detuvo: el contenedor debe estar parado/borrado.
                // El nombre del contenedor gestionado manda (el DB puede no
                // tenerlo si el agente nunca llegó a provisionarse).
                if ($state === 'running' && $container !== null) {
                    $this->docker->stop($container['name']);
                    $agent->save();
                }

                continue;
            }

            if ($state === null) {
                // Contenedor desaparecido (o nunca creado)
                if ($agent->isRunning()) {
                    $agent->status = AgentStatus::Offline;
                    $agent->save();
                    if ($agent->auto_restart) {
                        $this->start($agent);
                    }
                }

                continue;
            }

            if ($state === 'exited' || $state === 'dead') {
                // Fuera de policy: re-arrancar si tiene que estar vivo
                if ($agent->auto_restart) {
                    try {
                        $this->docker->start($container['name']);
                        $agent->status = AgentStatus::Starting;
                    } catch (DockerException $e) {
                        $agent->status = AgentStatus::Error;
                        Log::warning("reconcile: re-arranque falló {$agent->id}: {$e->getMessage()}");
                    }
                    $agent->save();
                } else {
                    $agent->status = AgentStatus::Offline;
                    $agent->save();
                }
            }

            if ($state === 'created') {
                // agent-runtime-reliability D3: creado sin arrancar (p. ej.
                // colision de IP en el arranque): misma politica que un crash.
                if ($agent->auto_restart) {
                    try {
                        $this->docker->start($container['name']);
                        $agent->status = AgentStatus::Starting;
                    } catch (DockerException $e) {
                        $agent->status = AgentStatus::Error;
                        Log::warning("reconcile: arranque del contenedor creado falló {$agent->id}: {$e->getMessage()}");
                    }
                    $agent->save();
                } else {
                    $agent->status = AgentStatus::Offline;
                    $agent->save();
                }
            }

            // Mantener container_id fresco
            if ($container['id'] !== $agent->container_id) {
                $agent->container_id = $container['id'];
                $agent->save();
            }
        }

        // 2. Contenedores gestionados sin agente en DB -> zombies: borrar
        $agentIds = Agent::pluck('id');
        foreach ($managed as $agentId => $container) {
            $local = (string) config('taap.instance', 'default');
            // Sin etiqueta de instancia (contenedores antiguos) -> tratar como
            // propia para no dejar huérfanos
            $instance = $container['instance'] !== '' ? $container['instance'] : $local;
            if ($instance !== $local
                || ($agentId === -1 || ! $agentIds->contains($agentId))) {
                if ($instance === $local) {
                    $this->docker->remove($container['name']);
                    Log::info("reconcile: contenedor zombie eliminado {$container['name']}");
                }
            }
        }
    }

    /* ================= cuota ================= */

    public function assertQuota(User $user, ?Agent $excluding = null): void
    {
        $running = $user->agents()
            ->whereNotIn('status', [AgentStatus::Stopped->value, AgentStatus::Offline->value])
            ->when($excluding, fn ($q, $a) => $q->whereKeyNot($a->id))
            ->count();

        if ($running >= $user->agentQuota()) {
            throw new QuotaExceededException(
                "Límite de agentes en ejecución alcanzado ({$running}/{$user->agentQuota()})."
            );
        }
    }

    public static function runtimeFor(Agent $agent): AgentRuntime
    {
        return $agent->runtime ?? AgentRuntime::Pi;
    }

    public function containerUrl(Agent $agent, int $port): string
    {
        // Los contenedores se hablan por nombre en las redes de TAAP
        return 'http://'.$agent->container_name.':'.$port;
    }
}
