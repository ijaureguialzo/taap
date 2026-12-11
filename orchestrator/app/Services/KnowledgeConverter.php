<?php

namespace App\Services;

use Symfony\Component\Process\Process;

/**
 * Conversión de archivos a Markdown (knowledge-bases D3): texto plano y
 * Markdown se leen directamente; formatos documentales (PDF, DOCX, PPTX,
 * XLSX, HTML, CSV, JSON, XML, EPUB, ZIP) se convierten con el CLI
 * `markitdown` (Symfony Process). Las imágenes NO van por aquí (son el
 * caption con el modelo de visión del pipeline, D3).
 *
 * El path del destino va RELATIVO al arbol de la KB o como ruta absoluta ya
 * resuelta por el llamador.
 */
class KnowledgeConverter
{
    /** Extensiones leídas directamente (sin conversión externa). */
    public const TEXT_READ_EXTENSIONS = ['md', 'markdown', 'txt', 'text'];

    /** Extensiones documentales → MarkItDown. */
    public const DOCUMENT_EXTENSIONS = ['pdf', 'docx', 'pptx', 'xlsx', 'html', 'csv', 'json', 'xml', 'epub', 'zip'];

    /** Extensiones de imágenes (caption con modelo de visión, no por aquí). */
    public const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png'];

    /** Timeout por conversión (segundos). */
    public const TIMEOUT = 300;

    /** CLI de conversión (override para tests/entornos). */
    public function __construct(protected string $binary = 'markitdown') {}

    /**
     * Devuelve la extension en minusculas normalizada, o null si no es conocida.
     */
    public function extensionOf(string $originalName): ?string
    {
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        return $ext === '' ? null : $ext;
    }

    /**
     * ¿El archivo es texto/Markdown (lectura directa)?
     */
    public function isTextRead(string $originalName): bool
    {
        $ext = $this->extensionOf($originalName);

        return $ext !== null && in_array($ext, self::TEXT_READ_EXTENSIONS, true);
    }

    /**
     * ¿El archivo es una imagen (captioning con modelo de visión)?
     */
    public function isImage(string $originalName): bool
    {
        $ext = $this->extensionOf($originalName);

        return $ext !== null && in_array($ext, self::IMAGE_EXTENSIONS, true);
    }

    /**
     * ¿El archivo es un formato documental conocido (MarkItDown)?
     */
    public function isDocument(string $originalName): bool
    {
        $ext = $this->extensionOf($originalName);

        return $ext !== null && in_array($ext, self::DOCUMENT_EXTENSIONS, true);
    }

    /**
     * Convierte el archivo a Markdown (contenido de texto).
     *
     * @param  string  $sourcePath  ruta absoluta del archivo original
     * @param  string|null  $outFile  ruta absoluta donde escribir el Markdown
     *                                derivado (solo para documentos, opción
     *                                de optimización: evita releer la salida)
     * @return string el Markdown resultante
     *
     * @throws \RuntimeException si el formato no es soportado, el proceso
     *                           falla o la salida queda vacía
     */
    public function convertToMarkdown(string $sourcePath, ?string $outFile = null): string
    {
        $originalName = basename($sourcePath);

        if ($this->isTextRead($originalName)) {
            $content = @file_get_contents($sourcePath);

            if ($content === false) {
                throw new \RuntimeException("no se pudo leer el archivo: {$originalName}");
            }

            return $content;
        }

        if (! $this->isDocument($originalName)) {
            throw new \RuntimeException("formato no soportado: {$originalName}");
        }

        $command = [$this->binary, $sourcePath];
        if ($outFile !== null) {
            $command[] = '-o';
            $command[] = $outFile;
        }

        $process = new Process($command);
        $process->setTimeout(self::TIMEOUT);
        $process->run();

        if (! $process->isSuccessful()) {
            $errOutput = trim($process->getErrorOutput()."\n".$process->getOutput());
            $message = $errOutput !== '' ? $errOutput : 'fallo desconocido en la conversión';

            throw new \RuntimeException("markitdown falló (rc={$process->getExitCode()}): {$message}");
        }

        if ($outFile !== null) {
            $content = @file_get_contents($outFile);
        } else {
            $content = $process->getOutput();
        }

        if ($content === false || trim((string) $content) === '') {
            throw new \RuntimeException('markitdown devolvió contenido vacío');
        }

        return (string) $content;
    }
}
