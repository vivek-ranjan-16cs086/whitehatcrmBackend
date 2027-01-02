<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class OpenApiContractTest extends TestCase
{
    /** json_decode keeps the last of two equal keys, but Swagger UI refuses the whole document. */
    public function test_swagger_has_no_duplicated_keys(): void
    {
        preg_match_all('/"(?:[^"\\\\]++|\\\\.)*+"(\s*:)?|[{}]/', file_get_contents(__DIR__.'/../../public/docs/openapi.json'), $tokens, PREG_SET_ORDER);
        $objects = $duplicates = [];
        foreach ($tokens as $token) {
            if ($token[0] === '{') {
                $objects[] = [];
            } elseif ($token[0] === '}') {
                array_pop($objects);
            } elseif (isset($token[1])) {
                $key = rtrim(substr($token[0], 0, -strlen($token[1])));
                $depth = count($objects) - 1;
                if (isset($objects[$depth][$key])) {
                    $duplicates[] = $key;
                }
                $objects[$depth][$key] = true;
            }
        }

        $this->assertSame([], $duplicates);
    }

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
