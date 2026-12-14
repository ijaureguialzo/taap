<?php

namespace Tests\Unit;

use Tests\TestCase;

/**
 * docs/deployment.md (exact-command-approval-grants 4.1): la doc de
 * despliegue indica la semántica del comando exacto y el cambio de
 * tool-level a exact-match.
 */
class DeploymentDocTest extends TestCase
{
    public function test_deployment_doc_documents_exact_match_semantics(): void
    {
        $doc = file_get_contents(base_path('../docs/deployment.md'));

        $this->assertStringContainsString('comando exacto', $doc);
        $this->assertStringContainsString('/data/approvals.json', $doc);
        $this->assertStringContainsString('agent.approval.granted', $doc);
        $this->assertStringContainsString('agent.approval.revoked', $doc);
        $this->assertStringContainsString('approval-grants', $doc);
        $this->assertStringContainsString('git status', $doc);
    }

    public function test_deployment_doc_documents_tool_level_to_exact_match_change(): void
    {
        $doc = file_get_contents(base_path('../docs/deployment.md'));

        $this->assertMatchesRegularExpression('/tool-level.*→.*comando exacto/i', $doc);
        $this->assertStringContainsString('always_allowed', $doc);
    }
}
