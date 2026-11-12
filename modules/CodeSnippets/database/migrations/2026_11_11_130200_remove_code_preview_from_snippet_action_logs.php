<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Snippet runs used to log the first 200 characters of the executed PHP
 * (details.code_preview) in the action log, which every signed-in user can
 * read. Snippets carry secrets often enough (a new password, an API key)
 * that the stored previews are removed; code_sha256 stays.
 *
 * Copies already mirrored to a client site's own activity log are out of
 * Control's reach and are not touched by this.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('action_logs')
            ->where('action_type', 'code_snippet_executed')
            ->where('details', 'like', '%code_preview%')
            ->orderBy('id')
            ->chunkById(200, function ($rows) {
                foreach ($rows as $row) {
                    $details = json_decode((string) $row->details, true);
                    if (! is_array($details) || ! array_key_exists('code_preview', $details)) {
                        continue;
                    }
                    unset($details['code_preview']);
                    DB::table('action_logs')->where('id', $row->id)->update(['details' => json_encode($details)]);
                }
            });
    }

    public function down(): void
    {
        // The removed previews can't be restored.
    }
};
