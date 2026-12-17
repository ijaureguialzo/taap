<?php

namespace App\Services;

use App\Agents\AgentEvent;
use App\Agents\EventSink;
use App\Models\Agent;
use App\Models\AgentEvent as ModelEvent;
use App\Models\ChatMessage;
use App\Models\Model;
use App\Support\Settings;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Curador entre turnos (agent-memory-and-communication D4). Agrega los
 * eventos y mensajes persistidos de un agente en la ventana reciente,
 * construye un prompt corto y llama al modelo configurado vía el Model Proxy
 * (mismo camino de upstream: claves fuera del alcance del caller). Si el LLM
 * falla, se conserva la síntesis anterior y se aplica un resumen heurístico
 * (herramientas + conteos de mensajes). Nunca bloquea ni escala el chat.
 */
class MemoryCurator
{
    public function __construct(protected CuratorModelCaller $caller) {}

    /**
     * Estados con turno activos/en curso: el curador salta en esos agentes
     * (design D4). Estado error: cuenta como reposo (el turno terminó con
     * fallo registrado y el usuario puede usar el resumen).
     */
    protected const ACTIVE_STATUSES = ['starting', 'working', 'waiting-approval'];

    /**
     * @return array<int, array{status: string, reason?: string}>
     */
    public function run(?Agent $agent = null): array
    {
        $agents = $agent !== null ? [$agent] : Agent::all();

        $results = [];
        foreach ($agents as $a) {
            $results[$a->id] = $this->curateAgent($a);
        }

        return $results;
    }

    /**
     * @return array{status: string, reason?: string}
     */
    public function curateAgent(Agent $agent): array
    {
        if (in_array($agent->status->value, self::ACTIVE_STATUSES, true)) {
            return ['status' => 'skipped', 'reason' => 'active turn'];
        }

        $windowMinutes = (int) config('taap.memory.curate_window_minutes', 120);
        $windowStart = now()->subMinutes(max(1, $windowMinutes));

        $events = $agent->events()
            ->where('occurred_at', '>=', $windowStart)
            ->orderBy('occurred_at')
            ->get();

        $messages = $agent->messages()
            ->where('created_at', '>=', $windowStart)
            ->orderBy('created_at')
            ->get();

        if ($events->isEmpty() && $messages->isEmpty()) {
            return ['status' => 'skipped', 'reason' => 'no recent events'];
        }

        $prompt = $this->buildPrompt($agent, $events, $messages, $windowStart);

        $llmBody = $this->tryLlm($prompt, $agent);
        $status = 'llm';

        if ($llmBody === null) {
            $llmBody = $this->fallbackSummary($events, $messages);
            $status = 'fallback';
        }

        if ($llmBody === null) {
            return ['status' => 'skipped', 'reason' => 'nothing to summarize'];
        }

        $hash = hash('sha256', $llmBody);

        $existing = $agent->synthesis()->first();
        if ($existing && $existing->hash === $hash) {
            return ['status' => 'unchanged'];
        }

        $agent->synthesis()->updateOrCreate(
            ['agent_id' => $agent->id],
            [
                'body' => $llmBody,
                'event_range' => $windowStart->toIso8601String().' -> '.now()->toIso8601String(),
                'generated_at' => now(),
                'hash' => $hash,
            ]
        );

        return ['status' => $status];
    }

    /**
     * @param  Collection<int, ModelEvent>  $events
     * @param  Collection<int, ChatMessage>  $messages
     * @param  Carbon|CarbonInterface  $windowStart
     */
    protected function buildPrompt(Agent $agent, $events, $messages, $windowStart): string
    {
        $toolCounts = [];
        foreach ($events as $event) {
            $payload = (array) ($event->payload ?? []);
            if ($event->type === 'tool.start') {
                $tool = (string) ($payload['tool'] ?? 'tool');
                $toolCounts[$tool] = ($toolCounts[$tool] ?? 0) + 1;
            }
        }

        $lines = [
            'Resume qué pasó con el agente «'.$agent->name.'» en la ventana reciente.',
            'Eventos: '.$events->count(),
        ];
        if ($toolCounts !== []) {
            $lines[] = 'Herramientas usadas: '.implode(', ', array_map(fn ($t, $c) => "$t x$c", array_keys($toolCounts), $toolCounts));
        }
        $lines[] = sprintf('Mensajes: %d (%d usuario, %d agente)',
            $messages->count(),
            $messages->where('author', 'user')->count(),
            $messages->where('author', 'agent')->count(),
        );

        $recent = $messages->take(6)->map(function ($m) {
            $author = $m->author === 'user' ? 'usuario' : 'agente';

            return sprintf('  [%s] %s', $author, mb_strimwidth((string) $m->content, 0, 220, '…'));
        })->all();
        if ($recent !== []) {
            $lines[] = 'Actividad reciente:';
            foreach ($recent as $line) {
                $lines[] = $line;
            }
        }

        $lines[] = 'Responde en español, en 2-4 líneas, sin markdown.';

        return implode("\n", $lines);
    }

    /** Llama al LLM por el Model Proxy (claves del proveedor dentro del orquestador). */
    protected function tryLlm(string $prompt, Agent $agent): ?string
    {
        $settings = app(Settings::class);
        $modelId = $settings->curatorModelId();

        if ($modelId === null) {
            return null;
        }

        $model = Model::find($modelId);
        if (! $model || ! $model->provider) {
            Log::warning('TaapMemoryCurate: modelo del curador %s no disponible (agente %s)', [$modelId, $agent->id]);

            return null;
        }

        try {
            return $this->caller->complete($model->provider, $model, $prompt);
        } catch (\Throwable $e) {
            // El fallo se registra en logs y en el panel de salud: se emite
            // un evento de error real del agente (deduplicado).
            Log::warning('TaapMemoryCurate falló (agente '.$agent->id.'): '.$e->getMessage());
            $this->registerFailureEvent($agent, $e->getMessage());

            return null;
        }
    }

    /**
     * Heurístico sin LLM: herramientas usadas + balance de mensajes del periodo.
     *
     * @param  Collection<int, mixed>  $events
     * @param  Collection<int, mixed>  $messages
     */
    protected function fallbackSummary($events, $messages): ?string
    {
        $toolCounts = [];
        foreach ($events as $event) {
            $payload = (array) ($event->payload ?? []);
            if ($event->type === 'tool.start') {
                $tool = (string) ($payload['tool'] ?? 'tool');
                $toolCounts[$tool] = ($toolCounts[$tool] ?? 0) + 1;
            }
        }

        $parts = [];
        if ($toolCounts !== []) {
            $parts[] = 'Herramientas usadas: '.implode(', ', array_map(fn ($t, $c) => "$t x$c", array_keys($toolCounts), array_values($toolCounts)));
        }
        $userMessages = $messages->where('author', 'user')->count();
        $agentMessages = $messages->where('author', 'agent')->count();
        if ($userMessages > 0 || $agentMessages > 0) {
            $parts[] = "Mensajes: $userMessages del usuario, $agentMessages del agente";
        }
        if ($parts === []) {
            return null;
        }

        return implode('. ', $parts).'.';
    }

    /**
     * Registra el fallo en logs y en el panel de salud (evento de error,
     * deduplicado por si el curador se repite).
     */
    protected function registerFailureEvent(Agent $agent, string $cause): void
    {
        $lastError = $agent->events()
            ->where('type', 'error')
            ->where('occurred_at', '>=', now()->subMinutes(30))
            ->latest('occurred_at')
            ->first();

        if ($lastError && $this->messageOf($lastError) === $cause) {
            return; // ya registrado hace menos de 30 min
        }

        try {
            $sink = app(EventSink::class);
            $sink->dispatch($agent, AgentEvent::error("Síntesis entre turnos falló: {$cause}"));
        } catch (\Throwable $e) {
            Log::warning('TaapMemoryCurate: no se pudo registrar el fallo en eventos: '.$e->getMessage());
        }
    }

    /**
     * @param  ModelEvent|null  $event
     */
    protected function messageOf($event): string
    {
        $payload = (array) ($event->payload ?? []);

        return (string) ($payload['message'] ?? '');
    }
}
