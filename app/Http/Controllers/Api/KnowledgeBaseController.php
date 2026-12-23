<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\KbArticle;
use App\Models\KbAttachment;
use App\Models\KbCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class KnowledgeBaseController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $categories = KbCategory::query()
            ->active()
            ->withCount(['articles as published_articles_count' => fn ($q) => $q->published()])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'slug', 'description', 'icon', 'sort_order']);

        $query = KbArticle::query()
            ->published()
            ->with([
                'category:id,name,slug,icon',
                'author:id,name',
            ])
            ->withCount('attachments');

        if ($categorySlug = trim((string) $request->query('category', ''))) {
            $query->whereHas('category', fn ($q) => $q->where('slug', $categorySlug)->where('is_active', true));
        }

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search): void {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('summary', 'like', "%{$search}%")
                    ->orWhere('content', 'like', "%{$search}%");
            });
        }

        $articles = $query
            ->orderByDesc('is_pinned')
            ->orderBy('sort_order')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->paginate(18);

        return response()->json([
            'categories' => $categories,
            'data' => $articles->items(),
            'meta' => [
                'current_page' => $articles->currentPage(),
                'last_page' => $articles->lastPage(),
                'total' => $articles->total(),
                'per_page' => $articles->perPage(),
            ],
        ]);
    }

    public function show(Request $request, string $slug): JsonResponse
    {
        $article = KbArticle::query()
            ->published()
            ->with([
                'category:id,name,slug,icon',
                'author:id,name,avatar_url',
                'attachments',
            ])
            ->where('slug', $slug)
            ->firstOrFail();

        $sessionKey = "kb_viewed_{$article->id}";
        if (! $request->session()->has($sessionKey)) {
            $article->increment('view_count');
            $article->refresh();
            $request->session()->put($sessionKey, true);
        }

        $related = KbArticle::query()
            ->published()
            ->where('id', '!=', $article->id)
            ->when($article->kb_category_id, fn ($q, $catId) => $q->where('kb_category_id', $catId))
            ->with('category:id,name,slug,icon')
            ->withCount('attachments')
            ->orderByDesc('is_pinned')
            ->orderByDesc('view_count')
            ->limit(4)
            ->get(['id', 'kb_category_id', 'title', 'slug', 'summary', 'is_pinned', 'view_count', 'published_at', 'created_at']);

        return response()->json([
            'data' => $article,
            'related' => $related,
            'already_helpful' => (bool) $request->session()->get("kb_helpful_{$article->id}", false),
        ]);
    }

    public function helpful(Request $request, string $slug): JsonResponse
    {
        $article = KbArticle::query()
            ->published()
            ->where('slug', $slug)
            ->firstOrFail();

        $sessionKey = "kb_helpful_{$article->id}";
        if ($request->session()->has($sessionKey)) {
            return response()->json([
                'helpful_count' => $article->helpful_count,
                'already_voted' => true,
            ]);
        }

        $article->increment('helpful_count');
        $article->refresh();
        $request->session()->put($sessionKey, true);

        return response()->json([
            'helpful_count' => $article->helpful_count,
            'already_voted' => true,
        ]);
    }

    public function downloadAttachment(Request $request, KbAttachment $attachment): StreamedResponse
    {
        $article = $attachment->article;
        $user = $request->user();
        $canViewDraft = $user && $user->isAdmin() && $user->hasPermission('knowledge_base.view');

        if (! $article || (! $article->is_published && ! $canViewDraft)) {
            abort(404);
        }

        $disk = Storage::disk($attachment->disk);
        if (! $disk->exists($attachment->path)) {
            abort(404, 'Dosya sunucuda bulunamadı.');
        }

        $attachment->increment('download_count');

        return $disk->download($attachment->path, $attachment->original_name);
    }
}
