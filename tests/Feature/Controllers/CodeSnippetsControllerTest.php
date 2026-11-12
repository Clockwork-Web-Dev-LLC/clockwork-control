<?php

use App\Models\ActionLog;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\RendersAuthenticatedPages;

uses(RendersAuthenticatedPages::class);

describe('CodeSnippetsController', function () {
    beforeEach(function () {
        $this->mockIssueCounterZero();
    });

    it('rejects execute when more than 15 sites are selected', function () {
        $response = $this->actingAs(User::factory()->create())
            ->postJson(route('snippets.execute'), [
                'site_ids' => range(1, 16),
                'code' => 'return 1;',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('site_ids');
    });

    it('logs only a hash of the executed code, and keeps the entry out of the client\'s activity log', function () {
        Http::fake([
            '*/code-snippet*' => Http::response(['ok' => true, 'output' => '', 'duration_ms' => 5], 200),
            '*' => Http::response(['ok' => true], 200),
        ]);
        $site = Site::factory()->withCompanionInstalled()->create([
            'domain' => 'snippet-target.example.com', 'companion_capabilities' => ['code-snippets'],
        ]);
        $code = "wp_set_password('correct-horse-battery', 1);";

        $this->actingAs(User::factory()->admin()->create())
            ->postJson(route('snippets.execute'), ['site_ids' => [$site->id], 'code' => $code])
            ->assertOk();

        $log = ActionLog::query()->where('action_type', ActionLog::TYPE_CODE_SNIPPET_EXECUTED)->sole();
        expect($log->details)->toHaveKey('code_sha256', hash('sha256', $code))
            ->not->toHaveKey('code_preview')
            ->and(json_encode($log->details))->not->toContain('correct-horse-battery');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/action-log/append'));
    });
});
