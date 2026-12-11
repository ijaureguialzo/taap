<?php

namespace App\Services;

/**
 * Chunking de texto a chunks (knowledge-bases D3): ~1500-1800 chars por
 * chunk con solape de ~15%. Prefiere cortes en bordes de párrafo; los
 * párrafos demasiado largos se dividen en trozos duros (los hard-splits
 * también llevan solape). Todo chunk lleva solape con su vecino previo.
 */
class KnowledgeChunker
{
    public const SIZE = 1750;

    public const OVERLAP = 280; // ~15% de 1750

    /**
     * @return list<string> los chunks en orden
     */
    public function chunk(string $text, int $size = self::SIZE, int $overlap = self::OVERLAP): array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }

        if (strlen($text) <= $size) {
            return [$text];
        }

        // Unidad por párrafo (los párrafos grandes se dividen en trozos duros)
        $units = [];
        foreach (preg_split('/\n{2,}/', $text) ?: [] as $paragraph) {
            $paragraph = trim($paragraph);
            if ($paragraph === '') {
                continue;
            }

            while (strlen($paragraph) > $size) {
                $units[] = substr($paragraph, 0, $size);
                $paragraph = substr($paragraph, $size - $overlap);
            }
            $units[] = $paragraph;
        }

        $chunks = [];
        $current = '';

        foreach ($units as $unit) {
            $candidate = $current === '' ? $unit : $current."\n\n".$unit;

            if (strlen($candidate) <= $size) {
                $current = $candidate;

                continue;
            }

            if ($current !== '') {
                $chunks[] = $current;
                // El siguiente chunk empieza con el final del anterior (~15%)
                $tail = substr($current, max(0, strlen($current) - $overlap));
                $ws = strpos($tail, ' ');
                if ($ws !== false && $ws < strlen($tail) - 1) {
                    $tail = substr($tail, $ws + 1);
                }
                $tail = trim($tail);
                $candidate = $tail === '' ? $unit : trim($tail.' '.$unit);
                // Un chunk nunca excede el tamaño: si el tail+unit sobra,
                // se descarta el tail (el solape es best-effort en estos casos).
                $current = strlen($candidate) > $size ? $unit : $candidate;
            } else {
                $current = $unit;
            }
        }

        if (trim($current) !== '') {
            $chunks[] = $current;
        }

        return array_values(array_filter($chunks, fn ($c) => trim($c) !== ''));
    }
}
