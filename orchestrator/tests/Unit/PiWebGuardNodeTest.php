<?php

namespace Tests\Unit;

use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\TestCase;

/**
 * Logica de bot-detection de Pi (agent-egress-enforcement) testada contra
 * el FICHERO TS real (taap-web-guard-core.ts): node (type stripping) sobre
 * una tabla de casos. Local (sin docker).
 */
class PiWebGuardNodeTest extends TestCase
{
    public function test_web_guard_logic_against_real_ts(): void
    {
        $script = <<<'JS'
            import * as m from './taap-web-guard-core.ts';
            const cases = [
                ['<html><head><style>#cmsg{animation: A 1.5s;}@keyframes A{0%{opacity:0;}99%{opacity:0;}100%{opacity:1;}}</style></head><body><p>Please enable JS and disable any ad blocker</p></body></html>', true],
                ['Just a moment... Checking your browser', true],
                ['CF-Error Details 403 Forbidden', true],
                ['<script data-cfasync="false" src="https://ct.captcha-delivery.com/ext.js"></script>', true],
                ['Enable JavaScript and cookies to continue', true],
                ['<html><body><h1>Bienvenido</h1><p>contenido normal</p></body></html>', false],
                ['curl: (7) Failed to connect', false],
                ['<html><body><h1>error</h1></body></html>', false],
                ['', false],
            ];
            const out = cases.map(([cmd, expect]) => [m.isBotChallengeContent(cmd)]);
            const msg = m.buildBotBlockedMessage();
            console.log(JSON.stringify({ out, msg }));
            JS;

        $p = new SymfonyProcess(['node', '--input-type=module', '-e', $script]);
        $p->setWorkingDirectory(base_path('resources/agents/pi'));
        $p->setTimeout(60);
        $p->run();

        $this->assertTrue($p->isSuccessful(), 'node: '.$p->getErrorOutput());

        $parsed = json_decode(trim($p->getOutput()), true);
        $this->assertIsArray($parsed);
        $this->assertSame([true, true, true, true, true, false, false, false, false], array_column($parsed['out'], 0));
        $this->assertStringContainsString('rechazo', $parsed['msg']);
    }
}
