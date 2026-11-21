<?php

namespace App\Http\Controllers\Api\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Brand;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AdminBrandController extends Controller
{
    /**
     * List all brands for admin.
     */
    public function index(Request $request): JsonResponse
    {
        $brands = Brand::withCount('products')
            ->orderBy('name')
            ->paginate($request->input('per_page', 20));

        return $this->successResponse($brands);
    }

    /**
     * Create global brand.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'logo' => ['nullable', 'string', 'url'],
            'description' => ['nullable', 'string', 'max:1000'],
            'website' => ['nullable', 'url', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $slugBase = Str::slug($validated['name']);
        $slug = $slugBase;
        $counter = 1;
        while (Brand::where('slug', $slug)->exists()) {
            $slug = $slugBase.'-'.$counter++;
        }

        $brand = Brand::create(array_merge($validated, [
            'slug' => $slug,
            'is_active' => $validated['is_active'] ?? true,
        ]));

        AuditLog::log('brand_created', Brand::class, $brand->id, null, null, ['name' => $brand->name], $request->user()->id);

        return $this->createdResponse($brand, 'Brand created successfully.');
    }

    /**
     * Update brand.
     */
    public function update(int $id, Request $request): JsonResponse
    {
        $brand = Brand::findOrFail($id);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'logo' => ['nullable', 'string', 'url'],
            'description' => ['nullable', 'string', 'max:1000'],
            'website' => ['nullable', 'url', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        if (isset($validated['name']) && $validated['name'] !== $brand->name) {
            $slugBase = Str::slug($validated['name']);
            $slug = $slugBase;
            $counter = 1;
            while (Brand::where('slug', $slug)->where('id', '!=', $brand->id)->exists()) {
                $slug = $slugBase.'-'.$counter++;
            }
            $validated['slug'] = $slug;
        }

        $brand->update($validated);

        return $this->successResponse($brand, 'Brand updated successfully.');
    }

    /**
     * Delete brand.
     */
    public function destroy(int $id, Request $request): JsonResponse
    {
        $brand = Brand::findOrFail($id);
        $brand->delete();

        return $this->successResponse(null, 'Brand deleted.');
    }
}
