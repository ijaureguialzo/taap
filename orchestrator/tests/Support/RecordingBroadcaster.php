<?php

namespace Tests\Support;

use Illuminate\Broadcasting\Broadcasters\Broadcaster;

/**
 * Broadcaster falso que REGISTRA las publicaciones en vez de hacerlas.
 *
 * realtime-chat-streaming D1: la publicacion es directa desde el proceso
 * emisor (sin salto de worker), asi que Queue::fake() ya no evita los
 * sockets reales hacia Reverb. Este broadcaster captura cada publicacion
 * (canales, evento, payload) para que los tests afirmen SOBRE ella sin
 * abrir una sola conexion.
 *
 * @method array<int, array{channels: list<string>, event: string, payload: array}> $broadcasts
 */
class RecordingBroadcaster extends Broadcaster
{
    /** @var list<array{channels: list<string>, event: string, payload: array}> */
    public array $broadcasts = [];

    public function broadcast(array $channels, $event, array $payload = []): void
    {
        $this->broadcasts[] = [
            'channels' => array_values(array_map(fn ($c) => (string) $c, (array) $channels)),
            'event' => (string) $event,
            'payload' => $payload,
        ];
    }

    /** Solo se usa en la ruta de autorizacion del socket, nunca al publicar. */
    public function auth($request)
    {
        return null;
    }

    public function validAuthenticationResponse($request, $result)
    {
        return null;
    }

    /** @return list<array{channels: list<string>, event: string, payload: array}> */
    public function broadcasts(): array
    {
        return $this->broadcasts;
    }

    /**
     * Las publicaciones de un tipo dado, en el orden emitido.
     *
     * @return list<array{channels: list<string>, event: string, payload: array}>
     */
    public function of(string $event): array
    {
        return array_values(array_filter(
            $this->broadcasts,
            fn (array $b) => $b['event'] === $event,
        ));
    }

    public function reset(): void
    {
        $this->broadcasts = [];
    }
}
