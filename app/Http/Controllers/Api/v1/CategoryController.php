<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Category;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class CategoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $loadCategories = static fn (): array => Category::active()
            ->roots()
            ->with(['children' => fn ($q) => $q->active()->with(['children' => fn ($cq) => $cq->active()])])
            ->orderBy('order')
            ->get()
            ->toArray();

        $categories = Cache::remember('public_categories_tree', 300, $loadCategories);
        if (! is_array($categories)) {
            Cache::forget('public_categories_tree');
            $categories = $loadCategories();
            Cache::put('public_categories_tree', $categories, 300);
        }

        return $this->successResponse($categories);
    }

    public function show(string $slugOrId): JsonResponse
    {
        $category = Category::active()
            ->when(
                ctype_digit($slugOrId),
                fn ($q) => $q->where('id', (int) $slugOrId),
                fn ($q) => $q->where('slug', $slugOrId)
            )
            ->with(['children' => fn ($q) => $q->active(), 'parent'])
            ->withCount('products')
            ->firstOrFail();

        return $this->successResponse($category);
    }
}
