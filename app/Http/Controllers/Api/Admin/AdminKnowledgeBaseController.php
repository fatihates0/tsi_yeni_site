<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\KbArticle;
use App\Models\KbAttachment;
use App\Models\KbCategory;
use App\Services\AuditLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AdminKnowledgeBaseController extends Controller
{
    public function __construct(
        private readonly AuditLogService $auditLog,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $categories = KbCategory::query()
            ->withCount('articles')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $query = KbArticle::query()
            ->with([
                'category:id,name,slug,icon',
                'author:id,name',
            ])
            ->withCount('attachments');

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search): void {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('summary', 'like', "%{$search}%")
                    ->orWhere('slug', 'like', "%{$search}%");
            });
        }

        if ($request->filled('category_id')) {
            $categoryId = $request->query('category_id');
            if ($categoryId === 'uncategorized') {
                $query->whereNull('kb_category_id');
            } else {
                $query->where('kb_category_id', (int) $categoryId);
            }
        }

        $status = trim((string) $request->query('status', ''));
        if ($status === 'published') {
            $query->where('is_published', true);
        } elseif ($status === 'draft') {
            $query->where('is_published', false);
        }

        $articles = $query
            ->orderByDesc('is_pinned')
            ->orderBy('sort_order')
            ->orderByDesc('id')
            ->paginate(20);

        $stats = [
            'total_articles' => KbArticle::query()->count(),
            'published_articles' => KbArticle::query()->where('is_published', true)->count(),
            'draft_articles' => KbArticle::query()->where('is_published', false)->count(),
            'total_views' => (int) KbArticle::query()->sum('view_count'),
            'total_downloads' => (int) KbAttachment::query()->sum('download_count'),
        ];

        return response()->json([
            'categories' => $categories,
            'stats' => $stats,
            'data' => $articles->items(),
            'meta' => [
                'current_page' => $articles->currentPage(),
                'last_page' => $articles->lastPage(),
                'total' => $articles->total(),
                'per_page' => $articles->perPage(),
            ],
        ]);
    }

    public function showArticle(KbArticle $article): JsonResponse
    {
        $article->load([
            'category:id,name,slug,icon',
            'author:id,name',
            'attachments',
        ]);

        return response()->json(['data' => $article]);
    }

    public function storeArticle(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:255'],
            'slug' => ['nullable', 'string', 'max:280', Rule::unique('kb_articles', 'slug')],
            'kb_category_id' => ['nullable', 'integer', 'exists:kb_categories,id'],
            'summary' => ['nullable', 'string', 'max:1000'],
            'content' => ['required', 'string', 'min:2'],
            'is_published' => ['boolean'],
            'is_pinned' => ['boolean'],
            'sort_order' => ['integer', 'min:0', 'max:999999'],
        ]);

        $slug = $this->resolveUniqueArticleSlug($validated['slug'] ?? $validated['title']);
        $isPublished = (bool) ($validated['is_published'] ?? true);

        $article = KbArticle::create([
            'kb_category_id' => $validated['kb_category_id'] ?? null,
            'author_id' => $request->user()->id,
            'title' => trim($validated['title']),
            'slug' => $slug,
            'summary' => isset($validated['summary']) ? trim($validated['summary']) : null,
            'content' => $validated['content'],
            'is_published' => $isPublished,
            'is_pinned' => (bool) ($validated['is_pinned'] ?? false),
            'sort_order' => (int) ($validated['sort_order'] ?? 0),
            'published_at' => $isPublished ? now() : null,
        ]);

        $article->load(['category:id,name,slug,icon', 'author:id,name', 'attachments']);

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.kb_article.created',
            module: 'knowledge_base',
            targetType: KbArticle::class,
            targetId: $article->id,
            newValues: ['title' => $article->title, 'slug' => $article->slug, 'is_published' => $article->is_published],
            request: $request,
        );

        return response()->json([
            'message' => 'Bilgi bankası konusu oluşturuldu.',
            'data' => $article,
        ], 201);
    }

    public function updateArticle(Request $request, KbArticle $article): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:255'],
            'slug' => ['nullable', 'string', 'max:280', Rule::unique('kb_articles', 'slug')->ignore($article->id)],
            'kb_category_id' => ['nullable', 'integer', 'exists:kb_categories,id'],
            'summary' => ['nullable', 'string', 'max:1000'],
            'content' => ['required', 'string', 'min:2'],
            'is_published' => ['boolean'],
            'is_pinned' => ['boolean'],
            'sort_order' => ['integer', 'min:0', 'max:999999'],
        ]);

        $slug = filled($validated['slug'] ?? null)
            ? $this->resolveUniqueArticleSlug($validated['slug'], $article->id)
            : $article->slug;

        $isPublished = (bool) ($validated['is_published'] ?? $article->is_published);
        $publishedAt = $article->published_at;
        if ($isPublished && ! $publishedAt) {
            $publishedAt = now();
        }

        $article->update([
            'kb_category_id' => $validated['kb_category_id'] ?? null,
            'title' => trim($validated['title']),
            'slug' => $slug,
            'summary' => isset($validated['summary']) ? trim($validated['summary']) : null,
            'content' => $validated['content'],
            'is_published' => $isPublished,
            'is_pinned' => (bool) ($validated['is_pinned'] ?? false),
            'sort_order' => (int) ($validated['sort_order'] ?? 0),
            'published_at' => $publishedAt,
        ]);

        $article->load(['category:id,name,slug,icon', 'author:id,name', 'attachments']);

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.kb_article.updated',
            module: 'knowledge_base',
            targetType: KbArticle::class,
            targetId: $article->id,
            newValues: ['title' => $article->title, 'slug' => $article->slug, 'is_published' => $article->is_published],
            request: $request,
        );

        return response()->json([
            'message' => 'Bilgi bankası konusu güncellendi.',
            'data' => $article,
        ]);
    }

    public function destroyArticle(Request $request, KbArticle $article): JsonResponse
    {
        $article->load('attachments');
        foreach ($article->attachments as $attachment) {
            Storage::disk($attachment->disk)->delete($attachment->path);
        }

        $title = $article->title;
        $id = $article->id;
        $article->delete();

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.kb_article.deleted',
            module: 'knowledge_base',
            targetType: KbArticle::class,
            targetId: $id,
            oldValues: ['title' => $title],
            request: $request,
        );

        return response()->json(['message' => 'Konu ve ekli dosyaları silindi.']);
    }

    public function uploadMedia(Request $request): JsonResponse
    {
        $request->validate([
            'file' => [
                'required',
                'file',
                'max:153600',
                'mimes:jpg,jpeg,png,webp,gif,mp4,webm,mov,m4v,ogg',
            ],
        ], [
            'file.required' => 'Lütfen bir fotoğraf veya video dosyası seçin.',
            'file.max' => 'Medya dosyası en fazla 150 MB olabilir.',
            'file.mimes' => 'Desteklenen medya türleri: JPG, PNG, WEBP, GIF, MP4, WEBM, MOV, M4V, OGG.',
        ]);

        $file = $request->file('file');
        $mime = (string) $file->getMimeType();
        $isVideo = str_starts_with($mime, 'video/')
            || in_array(strtolower($file->getClientOriginalExtension()), ['mp4', 'webm', 'mov', 'm4v', 'ogg'], true);

        if (! $isVideo && $file->getSize() > 15 * 1024 * 1024) {
            return response()->json(['message' => 'Fotoğraf boyutu en fazla 15 MB olabilir.'], 422);
        }

        $folder = $isVideo ? 'videos' : 'images';
        $ext = strtolower($file->getClientOriginalExtension() ?: ($isVideo ? 'mp4' : 'png'));
        $filename = Str::uuid()->toString().'.'.$ext;
        $file->storeAs("kb/{$folder}", $filename, 'public');

        return response()->json([
            'url' => "/kb-media/{$folder}/{$filename}",
            'type' => $isVideo ? 'video' : 'image',
            'name' => $file->getClientOriginalName(),
            'mime_type' => $mime,
            'size' => $file->getSize(),
        ], 201);
    }

    public function uploadAttachment(Request $request, KbArticle $article): JsonResponse
    {
        $validated = $request->validate([
            'file' => [
                'required',
                'file',
                'max:102400',
                'mimes:pdf,zip,rar,7z,tar,gz,txt,md,srt,ass,sub,vtt,json,xml,csv,xlsx,docx,pptx,exe,msi,dmg,apk,jpg,jpeg,png,webp,gif,mp4,webm,mp3,wav,flac,aac',
            ],
            'title' => ['nullable', 'string', 'max:255'],
        ], [
            'file.required' => 'Lütfen bir dosya seçin.',
            'file.max' => 'İndirilebilir dosya boyutu en fazla 100 MB olabilir.',
            'file.mimes' => 'Bu dosya uzantısı güvenlik nedeniyle desteklenmiyor.',
        ]);

        $file = $request->file('file');
        $originalName = $file->getClientOriginalName();
        $ext = strtolower($file->getClientOriginalExtension() ?: 'bin');
        $filename = Str::uuid()->toString().'.'.$ext;
        $path = $file->storeAs("kb/attachments/{$article->id}", $filename, 'public');

        $attachment = KbAttachment::create([
            'kb_article_id' => $article->id,
            'title' => filled($validated['title'] ?? null) ? trim($validated['title']) : $originalName,
            'original_name' => $originalName,
            'disk' => 'public',
            'path' => $path,
            'mime_type' => $file->getMimeType(),
            'size' => $file->getSize(),
            'sort_order' => (int) ($article->attachments()->max('sort_order') ?? 0) + 1,
        ]);

        return response()->json([
            'message' => 'Dosya konuya eklendi.',
            'data' => $attachment,
        ], 201);
    }

    public function destroyAttachment(Request $request, KbAttachment $attachment): JsonResponse
    {
        Storage::disk($attachment->disk)->delete($attachment->path);
        $attachment->delete();

        return response()->json(['message' => 'Dosya silindi.']);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'icon' => ['nullable', 'string', 'max:50'],
            'sort_order' => ['integer', 'min:0', 'max:999999'],
            'is_active' => ['boolean'],
        ]);

        $slug = $this->resolveUniqueCategorySlug($validated['name']);

        $category = KbCategory::create([
            'name' => trim($validated['name']),
            'slug' => $slug,
            'description' => isset($validated['description']) ? trim($validated['description']) : null,
            'icon' => $validated['icon'] ?? 'BookOpen',
            'sort_order' => (int) ($validated['sort_order'] ?? 0),
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ]);

        return response()->json([
            'message' => 'Kategori oluşturuldu.',
            'data' => $category,
        ], 201);
    }

    public function updateCategory(Request $request, KbCategory $category): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'icon' => ['nullable', 'string', 'max:50'],
            'sort_order' => ['integer', 'min:0', 'max:999999'],
            'is_active' => ['boolean'],
        ]);

        $category->update([
            'name' => trim($validated['name']),
            'description' => isset($validated['description']) ? trim($validated['description']) : null,
            'icon' => $validated['icon'] ?? $category->icon,
            'sort_order' => (int) ($validated['sort_order'] ?? 0),
            'is_active' => (bool) ($validated['is_active'] ?? $category->is_active),
        ]);

        return response()->json([
            'message' => 'Kategori güncellendi.',
            'data' => $category,
        ]);
    }

    public function destroyCategory(KbCategory $category): JsonResponse
    {
        $category->delete();

        return response()->json(['message' => 'Kategori silindi.']);
    }

    private function resolveUniqueArticleSlug(string $source, ?int $ignoreId = null): string
    {
        $base = Str::slug($source, '-', 'tr');
        if ($base === '') {
            $base = 'rehber-'.Str::lower(Str::random(6));
        }

        $slug = $base;
        $counter = 2;
        while (
            KbArticle::query()
                ->where('slug', $slug)
                ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->exists()
        ) {
            $slug = "{$base}-{$counter}";
            $counter++;
        }

        return $slug;
    }

    private function resolveUniqueCategorySlug(string $name): string
    {
        $base = Str::slug($name, '-', 'tr');
        if ($base === '') {
            $base = 'kategori-'.Str::lower(Str::random(6));
        }

        $slug = $base;
        $counter = 2;
        while (KbCategory::query()->where('slug', $slug)->exists()) {
            $slug = "{$base}-{$counter}";
            $counter++;
        }

        return $slug;
    }
}
