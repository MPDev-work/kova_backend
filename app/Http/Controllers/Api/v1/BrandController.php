<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BrandController extends Controller
{
    /**
     * List all active brands.
     */
    public function index(Request $request): JsonResponse
    {
        $brands = Brand::active()
            ->withCount('products')
            ->orderBy('name')
            ->get();

        return $this->successResponse($brands);
    }

    /**
     * Show single brand details.
     */
    public function show(string $slugOrId): JsonResponse
    {
        $brand = Brand::active()
            ->where(function ($q) use ($slugOrId) {
                $q->where('slug', $slugOrId)->orWhere('id', $slugOrId);
            })
            ->withCount('products')
            ->firstOrFail();

        return $this->successResponse($brand);
    }
}
