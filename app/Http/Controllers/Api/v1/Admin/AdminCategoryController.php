<?php

namespace App\Http\Controllers\Api\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Category;
use App\Services\Cloudinary\MediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AdminCategoryController extends Controller
{
    public function __construct(
        protected MediaService $mediaService
    ) {}
    /**
     * List all global categories.
     */
    public function index(Request $request): JsonResponse
    {
        $categories = Category::whereNull('store_id')
            ->roots()
            ->with(['children' => fn ($q) => $q->with('children')])
            ->orderBy('order')
            ->get();

        return $this->successResponse($categories);
    }

    /**
     * Create global category.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'parent_id' => ['nullable', 'integer', 'exists:categories,id'],
            'description' => ['nullable', 'string', 'max:1000'],
            'image' => ['nullable', 'string', 'url'],
            'order' => ['nullable', 'integer'],
            'is_active' => ['nullable', 'boolean'],
            'commission_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        $slugBase = Str::slug($validated['name']);
        $slug = $slugBase;
        $counter = 1;
        while (Category::where('slug', $slug)->exists()) {
            $slug = $slugBase.'-'.$counter++;
        }

        $category = Category::create(array_merge($validated, [
            'slug' => $slug,
            'is_active' => $validated['is_active'] ?? true,
        ]));

        AuditLog::log('category_created', Category::class, $category->id, null, null, ['name' => $category->name], $request->user()->id);

        return $this->createdResponse($category, 'Category created successfully.');
    }

    /**
     * Update global category.
     */
    public function update(int $id, Request $request): JsonResponse
    {
        $category = Category::findOrFail($id);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'parent_id' => ['nullable', 'integer', 'exists:categories,id', "not_in:{$id}"],
            'description' => ['nullable', 'string', 'max:1000'],
            'image' => ['nullable', 'string', 'url'],
            'order' => ['nullable', 'integer'],
            'is_active' => ['nullable', 'boolean'],
            'commission_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        if (isset($validated['name']) && $validated['name'] !== $category->name) {
            $slugBase = Str::slug($validated['name']);
            $slug = $slugBase;
            $counter = 1;
            while (Category::where('slug', $slug)->where('id', '!=', $category->id)->exists()) {
                $slug = $slugBase.'-'.$counter++;
            }
            $validated['slug'] = $slug;
        }

        $oldImage = $category->image;
        $category->update($validated);

        if (array_key_exists('image', $validated) && $oldImage && $oldImage !== $category->image) {
            $this->mediaService->scheduleDeleteByUrlOrMedia($oldImage);
        }

        return $this->successResponse($category, 'Category updated successfully.');
    }

    /**
     * Delete category and clean up its cloud image.
     */
    public function destroy(int $id, Request $request): JsonResponse
    {
        $category = Category::findOrFail($id);
        $oldImage = $category->image;
        $category->delete();

        if ($oldImage) {
            $this->mediaService->scheduleDeleteByUrlOrMedia($oldImage);
        }

        return $this->successResponse(null, 'Category deleted.');
    }
}
