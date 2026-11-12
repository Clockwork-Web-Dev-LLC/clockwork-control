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

it('removes the code preview from snippet runs logged before it stopped being stored', function () {
    $old = ActionLog::query()->create([
        'action_type' => ActionLog::TYPE_CODE_SNIPPET_EXECUTED, 'summary' => 'Executed code snippet', 'ok' => true, 'ran_at' => now(),
        'details' => ['code_sha256' => 'abc', 'code_preview' => "wp_set_password('hunter2', 1);", 'duration_ms' => 4],
    ]);

    (require base_path('modules/CodeSnippets/database/migrations/2026_11_11_130200_remove_code_preview_from_snippet_action_logs.php'))->up();

    expect($old->refresh()->details)->toBe(['code_sha256' => 'abc', 'duration_ms' => 4]);
});
