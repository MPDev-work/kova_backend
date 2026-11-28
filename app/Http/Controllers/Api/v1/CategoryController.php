<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Category;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CategoryController extends Controller
{
    /**
     * Get global category tree.
     */
    public function index(Request $request): JsonResponse
    {
        $categories = Category::active()
            ->roots()
            ->with(['children' => fn ($q) => $q->active()->with(['children' => fn ($cq) => $cq->active()])])
            ->orderBy('order')
            ->get();

        return $this->successResponse($categories);
    }

    /**
     * Show single category details.
     */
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
