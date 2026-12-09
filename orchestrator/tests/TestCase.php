<?php

namespace Tests;

use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;
use Tests\Support\RecordingBroadcaster;

abstract class TestCase extends BaseTestCase
{
    protected RecordingBroadcaster $broadcaster;

    protected function setUp(): void
    {
        parent::setUp();

        // FS compartido: los tests que crean usuarios (hook `created` ->
        // ensureFsDir) no deben tocar /data/fs real. El host_base tambien:
        // el esqueleto del agente (ensureFsSkeleton) lo usa para los
        // mounts de arena/carpeta y un valor por defecto de produccion
        // (/var/lib/taap) no existe en la maquina de desarrollo.
        $fsBase = sys_get_temp_dir().'/taap-fs-tests';
        if (! is_dir($fsBase)) {
            mkdir($fsBase, 0755, true);
        }
        config(['taap.fs.fs_base' => $fsBase, 'taap.fs.fs_host_base' => $fsBase]);

        // realtime-chat-streaming D1: la publicacion es directa desde el
        // proceso emisor (sin salto de worker), asi que Queue::fake() ya no
        // evita los sockets reales hacia Reverb. Un broadcaster falso captura
        // cada publicacion para que los tests afirmen SOBRE ella sin abrir
        // una sola conexion.
        //
        // Ojo: BroadcastManager::extend() REBINA el callback a $this (el
        // manager), asi que dentro del closure `$this` NO es el test: se
        // captura la instancia en una variable local y el closure la devuelve.
        $this->broadcaster = new RecordingBroadcaster();
        config([
            'broadcasting.default' => 'recording',
            'broadcasting.connections.recording' => ['driver' => 'recording'],
        ]);
        $captured = $this->broadcaster;
        $this->app->make(BroadcastManager::class)->extend(
            'recording',
            fn () => $captured,
        );
    }

    /**
     * Las publicaciones capturadas por el broadcaster falso, en el orden
     * emitido. Cada entrada: ['channels' => [...], 'event' => ..., 'payload' => ...].
     *
     * @return list<array{channels: list<string>, event: string, payload: array}>
     */
    protected function broadcasts(): array
    {
        return $this->broadcaster->broadcasts();
    }

    /**
     * Las publicaciones de un tipo de evento dado, en el orden emitido.
     *
     * @return list<array{channels: list<string>, event: string, payload: array}>
     */
    protected function broadcastsOf(string $event): array
    {
        return $this->broadcaster->of($event);
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
