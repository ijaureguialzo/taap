<?php

namespace App\Http\Controllers\Api;

use App\Enums\AgentRuntime;
use App\Http\Controllers\Controller;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RuntimeController extends Controller
{
    /**
     * Registro expuesto a los clientes (ios-model-runtime-compatibility,
     * design D2): los runtimes HABILITADOS para crear agentes, filtrados de
     * los soportados (configure-agent-runtime-availability D1/D2), con campos
     * minimos (id, label y formatos de alambre que consume). El resto de la
     * entrada del registro (imagen, volumes, command…) son detalles de
     * despliegue internos y no se exponen. Asi un runtime nuevo llega a los
     * clientes sin cambios en ellos (spec agent-runtimes), siempre que esté
     * habilitado.
     */
    public function index(Request $request): JsonResponse
    {
        // Solo los runtimes habilitados para crear agentes (configure-agent-
        // runtime-availability D1/D4): el registro interno y los filtros de
        // modelos conservan todos los soportados. Payload intacto.
        $enabled = app(Settings::class)->enabledRuntimeIds();

        return response()->json([
            'runtimes' => collect($enabled)->map(fn (string $id) => AgentRuntime::fromString($id))->map(
                fn (AgentRuntime $runtime) => [
                    'id' => $runtime->value,
                    'label' => $runtime->label(),
                    'formats' => $runtime->modelFormats(),
                ]
            )->all(),
        ]);
    }
}
