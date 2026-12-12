<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeployHookTest extends TestCase
{
    use RefreshDatabase;

    public function test_after_deploy_runs_with_the_system_token(): void
    {
        config(['app.system_token' => 'system-secret']);

        $this->postJson(route('api.after-deploy'), [], ['X-System-Token' => 'system-secret'])
            ->assertOk()
            ->assertJson(['message' => 'Done.']);
    }

    public function test_after_deploy_needs_the_right_token(): void
    {
        config(['app.system_token' => 'system-secret']);
        $this->postJson(route('api.after-deploy'), [], ['X-System-Token' => 'wrong'])->assertUnauthorized();

        config(['app.system_token' => null]);
        $this->postJson(route('api.after-deploy'))->assertUnauthorized();
    }
}
