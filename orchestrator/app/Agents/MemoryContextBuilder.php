<?php

namespace App\Agents;

use App\Models\Agent;
use App\Models\UserMemoryRoom;
use Illuminate\Support\Str;

/**
 * Prefija memoria + síntesis + sala compartida al contenido entregado al
 * runtime (design.md D2). El mensaje persistido en el chat se guarda SIN
 * el wrapper: el wrapper vive solo en la entrega. El contenido de la
 * memoria se marca como DATOS, no como instrucciones; la sala compartida se
 * etiqueta como «de otro agente, solo lectura».
 */
class MemoryContextBuilder
{
    protected const MAX_MEMORIES = 20;

    protected const MAX_ROOM_ENTRIES = 50;

    /**
     * @param  string  $content  El mensaje original (sin wrappear).
     * @return string El mensaje con la memoria prefijada, o el original si no hay nada que prefijar.
     */
    public function wrap(Agent $agent, string $content): string
    {
        $sections = [];

        $memories = $agent->memories()->orderByDesc('created_at')->limit(self::MAX_MEMORIES)->get();
        if ($memories->isNotEmpty()) {
            $lines = $memories->map(fn ($m) => '- '.$this->clip((string) $m->body, 500))->all();
            $sections[] = "[Memoria del agente]\n".implode("\n", $lines);
        }

        $synthesis = $agent->synthesis?->body;
        if (filled($synthesis)) {
            $sections[] = "[Síntesis entre turnos]\n".$this->clip((string) $synthesis, 2000);
        }

        $room = UserMemoryRoom::where('user_id', $agent->owner_id)
            ->with('entryAgent')
            ->orderBy('id')
            ->limit(self::MAX_ROOM_ENTRIES)
            ->get();
        if ($room->isNotEmpty()) {
            $lines = $room->map(function ($r) {
                $entryAgent = $r->entryAgent;
                $name = $entryAgent === null ? "agente #{$r->entry_agent_id}" : $entryAgent->name;

                return '- (de '.$name.', solo lectura) '.$this->clip((string) $r->entry_body, 500);
            })->all();
            $sections[] = "[Sala compartida del usuario]\n".implode("\n", $lines);
        }

        if ($sections === []) {
            return $content;
        }

        return implode("\n\n", $sections)."\n\n".$content;
    }

    protected function clip(string $text, int $max): string
    {
        $text = trim($text);

        return Str::limit($text, $max, '…');
    }
}
