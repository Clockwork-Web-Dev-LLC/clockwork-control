<?php

namespace Modules\Feedback\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Modules\Feedback\Models\FeedbackComment;
use Modules\Feedback\Models\FeedbackItem;
use Modules\Feedback\Services\FeedbackPromptBuilder;
use Symfony\Component\HttpFoundation\Response;

class FeedbackController extends Controller
{
    /**
     * Display the central Feedback Working List / Backlog dashboard.
     */
    public function index(Request $request): View
    {
        $query = FeedbackItem::query()->with(['user', 'comments.user']);

        // Filter by status tab (default: active if not specified)
        $status = $request->input('status', 'active');
        if ($status === 'active') {
            $query->whereIn('status', [FeedbackItem::STATUS_OPEN, FeedbackItem::STATUS_APPROVED, FeedbackItem::STATUS_IN_PROGRESS]);
        } elseif (in_array($status, [FeedbackItem::STATUS_OPEN, FeedbackItem::STATUS_APPROVED, FeedbackItem::STATUS_IN_PROGRESS, FeedbackItem::STATUS_RESOLVED, FeedbackItem::STATUS_DISMISSED], true)) {
            $query->where('status', $status);
        }

        // Filter by category type
        if ($type = $request->input('type')) {
            if (in_array($type, [FeedbackItem::TYPE_BUG, FeedbackItem::TYPE_TWEAK, FeedbackItem::TYPE_FEATURE, FeedbackItem::TYPE_COPY], true)) {
                $query->where('type', $type);
            }
        }

        // Filter by page path
        if ($path = $request->input('path')) {
            $query->where('path', $path);
        }

        // Search in title, content, path, route
        if ($search = trim((string) $request->input('q', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('content', 'like', "%{$search}%")
                    ->orWhere('path', 'like', "%{$search}%")
                    ->orWhere('route_name', 'like', "%{$search}%")
                    ->orWhereHas('user', function ($uq) use ($search) {
                        $uq->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
            });
        }

        $items = $query->orderByDesc('created_at')->paginate(25)->withQueryString();

        $stats = [
            'total' => FeedbackItem::count(),
            'open' => FeedbackItem::where('status', FeedbackItem::STATUS_OPEN)->count(),
            'approved' => FeedbackItem::where('status', FeedbackItem::STATUS_APPROVED)->count(),
            'in_progress' => FeedbackItem::where('status', FeedbackItem::STATUS_IN_PROGRESS)->count(),
            'resolved' => FeedbackItem::where('status', FeedbackItem::STATUS_RESOLVED)->count(),
        ];

        // Unique paths for dropdown filter
        $availablePaths = FeedbackItem::distinct('path')->pluck('path')->sort()->values();

        return view('feedback::index', [
            'items' => $items,
            'stats' => $stats,
            'availablePaths' => $availablePaths,
            'currentStatus' => $status,
            'currentType' => $request->input('type', ''),
            'currentPath' => $request->input('path', ''),
            'searchQuery' => $search,
        ]);
    }

    /**
     * Get active pins for the current URL path on the live page overlay.
     */
    public function pins(Request $request): JsonResponse
    {
        $rawPath = (string) $request->input('path', '/');
        $parsedPath = parse_url($rawPath, PHP_URL_PATH) ?: '/';

        $query = FeedbackItem::where('path', $parsedPath)
            ->with(['user', 'comments.user'])
            ->orderBy('id', 'asc');

        // Only show active pins on page overlay so resolved/dismissed pins disappear
        if ($request->filled('feedback_pin')) {
            $pinId = (int) $request->input('feedback_pin');
            $query->where(function ($q) use ($pinId) {
                $q->active()->orWhere('id', $pinId);
            });
        } elseif (! $request->boolean('include_resolved')) {
            $query->active();
        }

        $items = $query->get();

        $pins = $items->map(function (FeedbackItem $item, int $index) {
            return [
                'id' => $item->id,
                'number' => $index + 1,
                'title' => $item->title,
                'content' => $item->content,
                'type' => $item->type,
                'type_label' => $item->formattedType(),
                'type_class' => $item->typeBadgeClass(),
                'status' => $item->status,
                'status_class' => $item->statusBadgeClass(),
                'path' => $item->path,
                'route_name' => $item->route_name,
                'view_name' => $item->view_name,
                'metadata' => $item->metadata,
                'selector' => $item->selector,
                'element_tag' => $item->element_tag,
                'element_text' => $item->element_text,
                'x_pos' => $item->x_pos,
                'y_pos' => $item->y_pos,
                'created_at' => $item->created_at->diffForHumans(),
                'author' => [
                    'name' => $item->user ? $item->user->name : 'User',
                    'email' => $item->user ? $item->user->email : '',
                    'avatar' => $item->user ? $item->user->avatarUrl(48) : '',
                ],
                'comments_count' => $item->comments->count(),
                'comments' => $item->comments->map(fn (FeedbackComment $c) => [
                    'id' => $c->id,
                    'content' => $c->content,
                    'created_at' => $c->created_at->diffForHumans(),
                    'author' => [
                        'name' => $c->user ? $c->user->name : 'User',
                        'email' => $c->user ? $c->user->email : '',
                        'avatar' => $c->user ? $c->user->avatarUrl(40) : '',
                    ],
                ]),
                'claude_prompt' => $item->toClaudePrompt(),
            ];
        });

        return response()->json([
            'ok' => true,
            'path' => $parsedPath,
            'pins' => $pins,
            'count' => $pins->count(),
        ]);
    }

    /**
     * Store a newly created feedback note/pin from the live page or backlog.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'url' => ['required', 'string', 'max:2048', 'regex:/^(?:https?:\/\/|\/(?!\/))/i'],
            'path' => ['required', 'string', 'max:2048'],
            'title' => ['required', 'string', 'max:255'],
            'content' => ['required', 'string'],
            'type' => ['nullable', 'string', 'in:bug,tweak,feature,copy'],
            'route_name' => ['nullable', 'string', 'max:255'],
            'controller_action' => ['nullable', 'string', 'max:255'],
            'view_name' => ['nullable', 'string', 'max:255'],
            'selector' => ['nullable', 'string'],
            'element_tag' => ['nullable', 'string', 'max:50'],
            'element_text' => ['nullable', 'string'],
            'x_pos' => ['nullable', 'numeric'],
            'y_pos' => ['nullable', 'numeric'],
            'viewport_width' => ['nullable', 'integer'],
            'viewport_height' => ['nullable', 'integer'],
            'metadata' => ['nullable', 'array'],
        ]);

        $path = parse_url($validated['path'], PHP_URL_PATH) ?: '/';

        $routeName = ! empty($validated['route_name']) ? (string) $validated['route_name'] : null;
        $controllerAction = ! empty($validated['controller_action']) ? (string) $validated['controller_action'] : null;
        $viewName = ! empty($validated['view_name']) ? (string) $validated['view_name'] : null;

        // Auto-detect Route and Controller action via router if not passed from client
        if (! $routeName || ! $controllerAction) {
            try {
                $fakeReq = Request::create($path, 'GET');
                $route = app('router')->getRoutes()->match($fakeReq);
                if (! $routeName) {
                    $routeName = $route->getName();
                }
                if (! $controllerAction) {
                    $controllerAction = $route->getActionName();
                }
            } catch (\Throwable) {
                // Unmatched route or dynamic parameter error: safe fallback
            }
        }

        // Infer Blade view template file if not passed from client
        if (! $viewName) {
            $viewName = $this->resolveViewFile($routeName, $controllerAction);
        }

        $user = $request->user();
        $userId = $user ? $user->id : 1;

        $item = FeedbackItem::create([
            'user_id' => $userId,
            'url' => $validated['url'],
            'path' => $path,
            'route_name' => $routeName,
            'controller_action' => $controllerAction,
            'view_name' => $viewName,
            'selector' => $validated['selector'] ?? null,
            'element_tag' => $validated['element_tag'] ?? null,
            'element_text' => $validated['element_text'] ?? null,
            'x_pos' => (float) ($validated['x_pos'] ?? 0),
            'y_pos' => (float) ($validated['y_pos'] ?? 0),
            'viewport_width' => $validated['viewport_width'] ?? null,
            'viewport_height' => $validated['viewport_height'] ?? null,
            'type' => $validated['type'] ?? FeedbackItem::TYPE_TWEAK,
            'status' => FeedbackItem::STATUS_OPEN,
            'title' => $validated['title'],
            'content' => $validated['content'],
            'metadata' => $validated['metadata'] ?? [],
        ]);

        return response()->json([
            'ok' => true,
            'message' => 'Feedback logged successfully.',
            'item' => [
                'id' => $item->id,
                'title' => $item->title,
                'content' => $item->content,
                'type' => $item->type,
                'status' => $item->status,
                'selector' => $item->selector,
                'claude_prompt' => $item->toClaudePrompt(),
            ],
        ]);
    }

    /**
     * Add a threaded reply / comment to an existing feedback item.
     */
    public function storeComment(Request $request, FeedbackItem $feedback): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'content' => ['required', 'string'],
        ]);

        $this->abortIfFrozenFor($request, $feedback);

        $currentUser = $request->user();
        $comment = FeedbackComment::create([
            'feedback_item_id' => $feedback->id,
            'user_id' => $currentUser ? $currentUser->id : 1,
            'content' => $validated['content'],
        ]);

        if ($request->wantsJson()) {
            return response()->json([
                'ok' => true,
                'comment' => [
                    'id' => $comment->id,
                    'content' => $comment->content,
                    'created_at' => $comment->created_at->diffForHumans(),
                    'author' => [
                        'name' => $comment->user ? $comment->user->name : 'User',
                        'email' => $comment->user ? $comment->user->email : '',
                        'avatar' => $comment->user ? $comment->user->avatarUrl(40) : '',
                    ],
                ],
                'updated_prompt' => $feedback->fresh(['comments.user'])->toClaudePrompt(),
            ]);
        }

        return back()->with('status', 'Comment added.');
    }

    /**
     * Update status, category, or note contents.
     */
    public function update(Request $request, FeedbackItem $feedback): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:open,approved,in_progress,resolved,dismissed'],
            'type' => ['nullable', 'string', 'in:bug,tweak,feature,copy'],
            'title' => ['nullable', 'string', 'max:255'],
            'content' => ['nullable', 'string'],
        ]);

        $changes = array_filter($validated, fn ($v) => $v !== null);

        // Moving an item between statuses is the review decision itself, so it
        // belongs to admins; everyone else may only reword an item that is
        // still open (see abortIfFrozenFor()).
        if (! $this->isAdmin($request)) {
            abort_if(
                isset($changes['status']) && $changes['status'] !== $feedback->status,
                403,
                'Only administrators can change the status of a feedback item.',
            );
            $this->abortIfFrozenFor($request, $feedback);
        }

        $feedback->update($changes);

        if ($request->wantsJson()) {
            return response()->json([
                'ok' => true,
                'status' => $feedback->status,
                'status_class' => $feedback->statusBadgeClass(),
                'message' => 'Feedback updated.',
            ]);
        }

        return back()->with('status', 'Feedback updated.');
    }

    /**
     * Quick-approve a feedback item for implementation.
     */
    public function approve(Request $request, FeedbackItem $feedback): JsonResponse|RedirectResponse
    {
        $feedback->update(['status' => FeedbackItem::STATUS_APPROVED]);

        if ($request->wantsJson()) {
            return response()->json([
                'ok' => true,
                'status' => FeedbackItem::STATUS_APPROVED,
                'status_class' => $feedback->statusBadgeClass(),
                'message' => 'Feedback item approved for Claude implementation.',
            ]);
        }

        return back()->with('status', 'Feedback item approved for Claude implementation.');
    }

    /**
     * Return formatted Claude prompt for an item.
     */
    public function claudePrompt(FeedbackItem $feedback): JsonResponse
    {
        $feedback->load(['user', 'comments.user']);

        return response()->json([
            'ok' => true,
            'prompt' => $feedback->toClaudePrompt(),
        ]);
    }

    /**
     * Get compiled batch prompt for approved feedback items (or filtered by status).
     */
    public function batchPrompt(Request $request, FeedbackPromptBuilder $builder): JsonResponse
    {
        $rawStatus = (string) $request->input('status', FeedbackItem::STATUS_APPROVED);
        $allowedStatuses = [
            'all',
            FeedbackItem::STATUS_OPEN,
            FeedbackItem::STATUS_APPROVED,
            FeedbackItem::STATUS_IN_PROGRESS,
            FeedbackItem::STATUS_RESOLVED,
            FeedbackItem::STATUS_DISMISSED,
        ];
        $status = in_array($rawStatus, $allowedStatuses, true) ? $rawStatus : FeedbackItem::STATUS_APPROVED;

        $query = FeedbackItem::query()
            ->with(['user', 'comments.user'])
            ->orderBy('id', 'asc');

        if ($status !== 'all') {
            $query->where('status', $status);
        }

        $items = $query->get();

        if ($items->isEmpty()) {
            $msg = $status === FeedbackItem::STATUS_APPROVED
                ? 'No approved feedback items found yet. Click "Approve" on any open feedback item to add it to this batch.'
                : "No feedback items found with status '{$status}'.";

            return response()->json([
                'ok' => false,
                'count' => 0,
                'status' => $status,
                'message' => $msg,
                'prompt' => '',
            ]);
        }

        $title = match ($status) {
            FeedbackItem::STATUS_APPROVED => 'Implement Approved Feedback & Feature Requests',
            FeedbackItem::STATUS_OPEN => 'Address Open Feedback & Issues',
            'all' => 'Complete Feedback & Task Backlog Implementation',
            default => 'Implement Feedback Items',
        };

        return response()->json([
            'ok' => true,
            'count' => $items->count(),
            'status' => $status,
            'prompt' => $builder->buildForBatch($items, $title),
            'ids' => $items->pluck('id'),
        ]);
    }

    /**
     * Download structured markdown prompt file directly to the browser.
     */
    public function downloadPrompt(Request $request, FeedbackPromptBuilder $builder): Response|RedirectResponse
    {
        if ($id = $request->input('id')) {
            $item = FeedbackItem::with(['user', 'comments.user'])->findOrFail((int) $id);
            $prompt = $builder->buildForSingle($item);
            $filename = "clockwork-feedback-item-{$item->id}-".now()->format('Y-m-d').'.md';
        } else {
            $rawStatus = (string) $request->input('status', FeedbackItem::STATUS_APPROVED);
            $allowedStatuses = [
                'all',
                FeedbackItem::STATUS_OPEN,
                FeedbackItem::STATUS_APPROVED,
                FeedbackItem::STATUS_IN_PROGRESS,
                FeedbackItem::STATUS_RESOLVED,
                FeedbackItem::STATUS_DISMISSED,
            ];
            $status = in_array($rawStatus, $allowedStatuses, true) ? $rawStatus : FeedbackItem::STATUS_APPROVED;
            $query = FeedbackItem::query()
                ->with(['user', 'comments.user'])
                ->orderBy('id', 'asc');

            if ($status !== 'all') {
                $query->where('status', $status);
            }

            $items = $query->get();

            if ($items->isEmpty()) {
                return back()->with('status', "No items found with status '{$status}' to download.");
            }

            $title = match ($status) {
                FeedbackItem::STATUS_APPROVED => 'Implement Approved Feedback & Feature Requests',
                FeedbackItem::STATUS_OPEN => 'Address Open Feedback & Issues',
                'all' => 'Complete Feedback & Task Backlog Implementation',
                default => 'Implement Feedback Items',
            };

            $prompt = $builder->buildForBatch($items, $title);
            $filename = "clockwork-claude-{$status}-prompt-".now()->format('Y-m-d').'.md';
        }

        return response()->streamDownload(function () use ($prompt) {
            echo $prompt;
        }, $filename, [
            'Content-Type' => 'text/markdown; charset=UTF-8',
        ]);
    }

    /**
     * Mark all currently approved items as in_progress once handed off to Claude.
     */
    public function markApprovedInProgress(Request $request): JsonResponse|RedirectResponse
    {
        $count = FeedbackItem::where('status', FeedbackItem::STATUS_APPROVED)->count();
        FeedbackItem::where('status', FeedbackItem::STATUS_APPROVED)->update(['status' => FeedbackItem::STATUS_IN_PROGRESS]);

        if ($request->wantsJson()) {
            return response()->json([
                'ok' => true,
                'count' => $count,
                'message' => "Marked {$count} approved items as In Progress.",
            ]);
        }

        return back()->with('status', "Marked {$count} approved items as In Progress.");
    }

    /**
     * Mark all approved feedback items as Resolved.
     */
    public function markApprovedResolved(Request $request): JsonResponse|RedirectResponse
    {
        $count = FeedbackItem::where('status', FeedbackItem::STATUS_APPROVED)->count();
        FeedbackItem::where('status', FeedbackItem::STATUS_APPROVED)->update(['status' => FeedbackItem::STATUS_RESOLVED]);

        if ($request->wantsJson()) {
            return response()->json([
                'ok' => true,
                'count' => $count,
                'message' => "Marked {$count} approved items as Resolved.",
            ]);
        }

        return back()->with('status', "Marked {$count} approved items as Resolved.");
    }

    /**
     * Delete a feedback item.
     */
    public function destroy(Request $request, FeedbackItem $feedback): JsonResponse|RedirectResponse
    {
        // Admins can delete anything. Everyone else can only withdraw their
        // own note, and only before it has been reviewed.
        if (! $this->isAdmin($request)) {
            abort_unless(
                $feedback->status === FeedbackItem::STATUS_OPEN && $feedback->user_id === $request->user()?->id,
                403,
                'Only administrators can delete feedback that is not your own open item.',
            );
        }

        $feedback->delete();

        if (request()->wantsJson()) {
            return response()->json([
                'ok' => true,
                'message' => 'Feedback item deleted.',
            ]);
        }

        return redirect()->route('feedback.index')->with('status', 'Feedback item deleted.');
    }

    private function isAdmin(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User && $user->isAdmin();
    }

    /**
     * An item's text and discussion thread are compiled verbatim into the
     * prompt handed to an AI coding agent as team-approved work. Approval is
     * therefore a statement about a specific text: once an item has left
     * `open`, only an admin may change what it says or add to its thread —
     * otherwise anyone could rewrite the instructions after the review.
     */
    private function abortIfFrozenFor(Request $request, FeedbackItem $feedback): void
    {
        if ($feedback->status === FeedbackItem::STATUS_OPEN || $this->isAdmin($request)) {
            return;
        }

        abort(403, 'This feedback item has been reviewed. Only administrators can change it or add to its discussion.');
    }

    /**
     * Infer the relative Blade view template path based on route name or controller action.
     */
    private function resolveViewFile(?string $routeName, ?string $controllerAction): ?string
    {
        if ($routeName) {
            $candidate = str_replace('.', '/', $routeName);
            if (file_exists(resource_path("views/{$candidate}.blade.php"))) {
                return "resources/views/{$candidate}.blade.php";
            }
            if (file_exists(resource_path("views/dashboard/{$candidate}.blade.php"))) {
                return "resources/views/dashboard/{$candidate}.blade.php";
            }

            // Check module views e.g. feedback.index -> modules/Feedback/resources/views/index.blade.php
            $parts = explode('.', $routeName);
            $moduleCandidate = ucfirst($parts[0]);
            $viewCandidate = implode('/', array_slice($parts, 1)) ?: 'index';
            $moduleViewPath = base_path("modules/{$moduleCandidate}/resources/views/{$viewCandidate}.blade.php");
            if (file_exists($moduleViewPath)) {
                return "modules/{$moduleCandidate}/resources/views/{$viewCandidate}.blade.php";
            }
        }

        if ($controllerAction && str_contains($controllerAction, 'Modules\\')) {
            if (preg_match('/Modules\\\\([^\\\\]+)\\\\Http\\\\Controllers\\\\([^@]+)Controller@(.*)/', $controllerAction, $matches)) {
                $module = $matches[1];
                $action = strtolower($matches[3]);
                $moduleViewPath = base_path("modules/{$module}/resources/views/{$action}.blade.php");
                if (file_exists($moduleViewPath)) {
                    return "modules/{$module}/resources/views/{$action}.blade.php";
                }
            }
        }

        return null;
    }
}
