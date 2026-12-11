<?php

namespace Tests\Unit;

use App\Services\KnowledgeConverter;
use Tests\TestCase;

/**
 * Conversión de archivos a Markdown (knowledge-bases D3/task 4.2):
 * texto/Markdown read directo; formatos documentales vía MarkItDown.
 */
class KnowledgeConverterTest extends TestCase
{
    protected string $fixtures = __DIR__.'/../Fixtures/kb';

    protected function venvBinary(): string
    {
        $venv = '/tmp/kb-venv/bin/markitdown';

        if (! is_file($venv)) {
            $this->markTestSkipped('markitdown no disponible en /tmp/kb-venv (tests de conversión)');
        }

        return $venv;
    }

    public function test_reads_markdown_directly_without_markitdown(): void
    {
        $converter = new KnowledgeConverter('definitely-not-a-real-binary');

        $content = $converter->convertToMarkdown($this->fixtures.'/fixture.md');

        $this->assertStringContainsString('Fixture Markdown', $content);
        $this->assertStringContainsString('punto uno', $content);
    }

    public function test_converts_docx_via_markitdown(): void
    {
        $converter = new KnowledgeConverter($this->venvBinary());

        $tmp = tempnam(sys_get_temp_dir(), 'kb-md');
        $content = $converter->convertToMarkdown($this->fixtures.'/fixture.docx', $tmp);

        $this->assertStringContainsString('Fixture DOCX', $content);
        $this->assertFileExists($tmp);
        @unlink($tmp);
    }

    public function test_converts_pdf_via_markitdown(): void
    {
        $converter = new KnowledgeConverter($this->venvBinary());

        $content = $converter->convertToMarkdown($this->fixtures.'/fixture.pdf');

        $this->assertStringContainsString('Fixture PDF', $content);
    }

    public function test_rejects_unsupported_extension(): void
    {
        $converter = new KnowledgeConverter('markitdown');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('formato no soportado');

        $converter->convertToMarkdown($this->fixtures.'/fixture.unknown');
    }

    public function test_throws_on_markitdown_failure(): void
    {
        $converter = new KnowledgeConverter('/bin/false');

        $this->expectException(\RuntimeException::class);

        $converter->convertToMarkdown($this->fixtures.'/fixture.docx');
    }

    public function test_is_image_and_document_classification(): void
    {
        $converter = new KnowledgeConverter('markitdown');

        $this->assertTrue($converter->isTextRead('notas.md'));
        $this->assertTrue($converter->isTextRead('texto.txt'));

        $this->assertTrue($converter->isDocument('documento.pdf'));
        $this->assertTrue($converter->isDocument('hoja.docx'));
        $this->assertTrue($converter->isDocument('tabla.xlsx'));
        $this->assertTrue($converter->isDocument('pagina.html'));
        $this->assertTrue($converter->isDocument('datos.csv'));
        $this->assertTrue($converter->isDocument('config.json'));
        $this->assertTrue($converter->isDocument('doc.xml'));
        $this->assertTrue($converter->isDocument('libro.epub'));
        $this->assertTrue($converter->isDocument('archivos.zip'));

        $this->assertTrue($converter->isImage('foto.jpg'));
        $this->assertTrue($converter->isImage('captura.png'));

        $this->assertFalse($converter->isImage('documento.pdf'));
        $this->assertFalse($converter->isDocument('foto.jpg'));
        $this->assertFalse($converter->isTextRead('documento.pdf'));
    }
}
