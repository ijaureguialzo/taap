<?php

namespace App\Services;

use RuntimeException;

/**
 * Canal entre agentes sin conexión explícita (agent-graph, design D7).
 * La web muestra el mensaje legible; la API responde 403.
 */
class AgentConnectionMissingException extends RuntimeException
{
}
