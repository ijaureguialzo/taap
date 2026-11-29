<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\Support\RequiresDocker;
use Tests\TestCase;

/**
 * Logica de grants de Pi (agent-approval-grants) testeada contra el
 * FICHERO TS real (taap-grants.ts): node 24 dentro de la imagen taap/pi:local.
 * Sin Docker, el test se salta.
 */
class PiGrantsNodeTest extends TestCase
{
    use RequiresDocker;

    public function test_grants_logic_against_real_ts(): void
    {
        $this->skipUnlessDocker(['taap/pi:local']);

        $tmp = sys_get_temp_dir().'/taap-grants-'.uniqid('', false);
        File::ensureDirectoryExists($tmp);
        try {
            File::copy(base_path('resources/agents/pi/taap-grants.ts'), $tmp.'/taap-grants.ts');
            file_put_contents($tmp.'/in.json', json_encode([
                'cases' => [
                    ['cmd' => 'git status', 'grants' => ['git status'], 'expect_granted' => true],
                    ['cmd' => '  git   status  ', 'grants' => ['git status'], 'expect_granted' => true],
                    ['cmd' => 'git commit', 'grants' => ['git status'], 'expect_granted' => false],
                    ['cmd' => '  ', 'grants' => ['git status'], 'expect_granted' => false],
                    ['cmd' => '', 'grants' => ['git status'], 'expect_granted' => false],
                    ['cmd' => 'ls -la /workspace', 'grants' => ['ls -la /workspace', 'ls -la /etc'], 'expect_granted' => true],
                ],
                'files' => [
                    ['raw' => '{"v":1,"grants":[{"command":"git status"},{"command":"npm test","at":"2026-01-01T00:00:00Z"}]}', 'expect' => ['git status', 'npm test']],
                    ['raw' => '{"v":1,"grants":null}', 'expect' => []],
                    ['raw' => 'not json at all', 'expect' => []],
                    ['raw' => '{"v":1,"grants":[{"command":""},{"command":42},{"command":"ls"}]}', 'expect' => ['ls']],
                    ['raw' => '{"v":1,"grants":[{"command":"  git   status  "}]}', 'expect' => ['git status']],
                ],
            ], JSON_PRETTY_PRINT));

            $script = <<<'JS'
                import * as fs from 'node:fs';
                import * as m from '/x/taap-grants.ts';
                const { cases, files } = JSON.parse(fs.readFileSync('/x/in.json', 'utf8'));

                const granted = cases.map((c) => [c.cmd, m.isGranted(c.cmd, c.grants)]);
                const parsed = files.map((f) => [m.parseGrantsFile(f.raw)]);

                fs.writeFileSync('/x/result.json', JSON.stringify({ granted, parsed }));
                JS;

            $p = new SymfonyProcess([
                'docker', 'run', '--rm',
                '-v', $tmp.':/x',
                '--entrypoint', 'node',
                'taap/pi:local',
                '--input-type=module', '-e', $script,
            ]);
            $p->setTimeout(90);
            usleep(1_000_000);
            $p->run();
            $this->assertTrue($p->isSuccessful(), 'node: '.$p->getErrorOutput());

            $results = null;
            $deadline = microtime(true) + 15;
            while (microtime(true) < $deadline) {
                $raw = @file_get_contents($tmp.'/result.json');
                $decoded = $raw === false ? null : json_decode((string) $raw, true);
                if (is_array($decoded) && isset($decoded['granted'], $decoded['parsed'])) {
                    $results = $decoded;
                    break;
                }
                usleep(500_000);
            }
            $this->assertNotNull($results, 'result.json no llego completo (FUSE); '.@file_get_contents($tmp.'/result.json'));

            // isGranted
            $cases = json_decode((string) (file_get_contents($tmp.'/in.json')), true)['cases'];
            foreach ($cases as $i => $c) {
                $this->assertSame($c['expect_granted'], $results['granted'][$i][1], "isGranted({$c['cmd']})");
            }

            // parseGrantsFile
            $files = json_decode((string) (file_get_contents($tmp.'/in.json')), true)['files'];
            foreach ($files as $i => $f) {
                $this->assertSame($f['expect'], $results['parsed'][$i][0], "parseGrantsFile({$f['raw']})");
            }
        } finally {
            File::deleteDirectory($tmp);
        }
    }
}
