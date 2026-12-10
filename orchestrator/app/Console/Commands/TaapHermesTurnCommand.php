<?php

namespace App\Console\Commands;

use App\Agents\HermesAdapter;
use App\Agents\MemoryContextBuilder;
use App\Enums\AgentStatus;
use App\Models\Agent;
use Illuminate\Console\Command;

/**
 * Coproceso desatendido para una corrida Hermes (la peticion HTTP de
 * streaming puede durar minutos/horas; no debe bloquear al bridge).
 * Lo lanza ChatService via proc_open; sus eventos van al EventSink (DB+Reverb).
 */
class TaapHermesTurnCommand extends Command
{
    protected $signature = 'taap:hermes-turn {agentId} {messageId}';

    protected $description = 'Ejecuta una corrida de chat contra el gateway Hermes de un agente';

    public function handle(HermesAdapter $adapter): int
    {
        $agent = Agent::find($this->argument('agentId'));
        if (! $agent) {
            return self::SUCCESS;
        }

        $message = $agent->messages()->find($this->argument('messageId'));
        if (! $message) {
            return self::SUCCESS;
        }

        // Si el turno vino de un autolarranque (envío desde el chat a un
        // agente detenido), el gateway aún está arrancando: el bridge pasa
        // el estado a listo en cuanto responde; lo esperamos hasta 60 s
        // para no perder el mensaje en una conexión que nadie atiende.
        $waited = 0;
        while ($agent->status === AgentStatus::Starting && $waited < 60) {
            sleep(5);
            $waited += 5;
            $agent->refresh();
        }

        $content = app(MemoryContextBuilder::class)->wrap($agent, $message->content);

        $adapter->sendUserMessage($agent, $content, $message->user_id);

        return self::SUCCESS;
    }
}
