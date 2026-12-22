<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class OpenApiContractTest extends TestCase
{
    public function test_swagger_documents_lead_and_team_project_assignments(): void
    {
        $spec = json_decode(file_get_contents(__DIR__.'/../../public/docs/openapi.json'), true, 512, JSON_THROW_ON_ERROR);
        $paths = $spec['paths'];
        foreach (['/leads', '/get-leads', '/followup-leads', '/due_followup_leads'] as $path) {
            $params = array_column($paths[$path]['get']['parameters'], null, 'name');
            $this->assertSame('integer', $params['project_id']['schema']['type'], $path);
            $this->assertSame('array', $params['project_ids[]']['schema']['type'], $path);
            $this->assertTrue($params['project_ids[]']['explode'], $path);
        }
        foreach (['/create-lead', '/leads/update-lead-status/{id}'] as $path) {
            $schema = $paths[$path]['post']['requestBody']['content']['application/json']['schema'];
            $this->assertTrue($schema['properties']['project_id']['nullable']);
            $this->assertNotContains('project_id', $schema['required']);
        }
        $this->assertContains('note', $schema['required']);
        $schemas = $spec['components']['schemas'];
        foreach (['projects', 'teams'] as $field) {
            $this->assertSame('array', $schemas['User']['properties'][$field]['type']);
        }
        $this->assertArrayHasKey('project_ids', $schemas['TeamInput']['properties']);
        $this->assertArrayHasKey('member_projects', $schemas['TeamInput']['properties']);
    }
}
