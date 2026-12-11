<?php

namespace Tests\Unit;

use App\Services\KnowledgeChunker;
use Tests\TestCase;

/**
 * Chunker (knowledge-bases D3, task 4.4): ~1750 chars con solape ~15%.
 */
class KnowledgeChunkerTest extends TestCase
{
    public function test_empty_text_returns_no_chunks(): void
    {
        $this->assertSame([], app(KnowledgeChunker::class)->chunk('   '));
    }

    public function test_short_text_returns_single_chunk(): void
    {
        $text = 'Párrafo corto. Sin dividirse.';

        $result = app(KnowledgeChunker::class)->chunk($text, 1000, 150);

        $this->assertSame([$text], $result);
    }

    public function test_long_text_is_split_into_chunks_within_size(): void
    {
        $text = str_repeat('palabra ', 400); // ~3200 chars (1 sola línea)

        $chunks = app(KnowledgeChunker::class)->chunk($text, 900, 140);

        $this->assertGreaterThanOrEqual(3, count($chunks));
        foreach ($chunks as $c) {
            $this->assertLessThanOrEqual(900, strlen($c));
        }
    }

    public function test_chunks_overlap_each_other(): void
    {
        $text = str_repeat('elemento ', 400); // larga línea, hard-split

        $chunks = app(KnowledgeChunker::class)->chunk($text, 900, 140);

        $this->assertGreaterThanOrEqual(3, count($chunks));

        // El empalme entre chunks debe tener solape: la cola del chunk N
        // aparece (parcialmente) al principio del chunk N+1 (o en su interior)
        for ($i = 1; $i < count($chunks); $i++) {
            $tail = substr($chunks[$i - 1], -120);
            $this->assertStringContainsString(trim($tail), $chunks[$i]);
        }
    }

    public function test_paragraphs_are_kept_whole_where_possible(): void
    {
        $text = "Parrafo uno.\n\nParrafo dos.\n\nParrafo tres.\n\nParrafo cuatro.";

        $chunks = app(KnowledgeChunker::class)->chunk($text, 40, 10);

        $this->assertGreaterThanOrEqual(2, count($chunks));
        foreach ($chunks as $c) {
            $this->assertStringContainsString('Parrafo', $c);
        }
    }

    public function test_markdown_is_chunked(): void
    {
        $text = "# Titulo\n\n## Seccion\n\nTexto del markdown con contenido largo para forzar varios chunks. ".str_repeat('relleno ', 500);

        $chunks = app(KnowledgeChunker::class)->chunk($text, 600, 90);

        $this->assertGreaterThanOrEqual(2, count($chunks));
        $this->assertStringContainsString('# Titulo', $chunks[0]);
        $this->assertStringContainsString('## Seccion', $chunks[0]);
        foreach ($chunks as $c) {
            $this->assertLessThanOrEqual(600, strlen($c));
        }
    }

    public function test_single_oversized_paragraph_still_chunks_within_size(): void
    {
        $text = str_repeat('lorem ipsum dolor sit amet ', 200); // 1 solo párrafo, ~4400 chars

        $chunks = app(KnowledgeChunker::class)->chunk($text, 1200, 180);

        $this->assertGreaterThanOrEqual(2, count($chunks));
        foreach ($chunks as $c) {
            $this->assertLessThanOrEqual(1200, strlen($c));
        }
    }
}
