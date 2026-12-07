<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Services\Cart\CartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CartController extends Controller
{
    public function __construct(
        protected CartService $cartService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user('sanctum');
        $sessionId = $request->header('X-Session-ID') ?? $request->input('session_id');

        $cart = $this->cartService->getOrCreateCart($user, $sessionId);
        $summary = $this->cartService->getCartSummary($cart);

        return $this->successResponse($summary);
    }

    public function addItem(Request $request): JsonResponse
    {
        $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
            'quantity' => ['required', 'integer', 'min:1', 'max:100'],
        ]);

        $user = $request->user('sanctum');
        $sessionId = $request->header('X-Session-ID') ?? $request->input('session_id');

        $cart = $this->cartService->getOrCreateCart($user, $sessionId);

        $cartItem = $this->cartService->addItem(
            $cart,
            (int) $request->input('product_id'),
            (int) $request->input('quantity', 1),
            $request->input('variant_id') ? (int) $request->input('variant_id') : null
        );

        $summary = $this->cartService->getCartSummary($cart);

        return $this->successResponse([
            'item' => $cartItem,
            'cart' => $summary,
        ], 'Product added to cart.');
    }

    public function updateItem(int $id, Request $request): JsonResponse
    {
        $request->validate([
            'quantity' => ['required', 'integer', 'min:0', 'max:100'],
        ]);

        $user = $request->user('sanctum');
        $sessionId = $request->header('X-Session-ID') ?? $request->input('session_id');

        $cart = $this->cartService->getOrCreateCart($user, $sessionId);

        $this->cartService->updateItemQuantity($cart, $id, (int) $request->input('quantity'));
        $summary = $this->cartService->getCartSummary($cart);

        return $this->successResponse($summary, 'Cart updated.');
    }

    public function removeItem(int $id, Request $request): JsonResponse
    {
        $user = $request->user('sanctum');
        $sessionId = $request->header('X-Session-ID') ?? $request->input('session_id');

        $cart = $this->cartService->getOrCreateCart($user, $sessionId);
        $this->cartService->removeItem($cart, $id);
        $summary = $this->cartService->getCartSummary($cart);

        return $this->successResponse($summary, 'Item removed from cart.');
    }

    public function bulkRemoveItems(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'item_ids' => ['required', 'array', 'min:1', 'max:100'],
            'item_ids.*' => ['required', 'integer', 'min:1'],
        ]);

        $user = $request->user('sanctum');
        $sessionId = $request->header('X-Session-ID') ?? $request->input('session_id');

        $cart = $this->cartService->getOrCreateCart($user, $sessionId);
        $removedCount = $this->cartService->removeItems($cart, $validated['item_ids']);
        $summary = $this->cartService->getCartSummary($cart);

        $label = $removedCount === 1 ? '1 item removed from cart.' : "{$removedCount} items removed from cart.";

        return $this->successResponse($summary, $label);
    }

    public function clear(Request $request): JsonResponse
    {
        $user = $request->user('sanctum');
        $sessionId = $request->header('X-Session-ID') ?? $request->input('session_id');

        $cart = $this->cartService->getOrCreateCart($user, $sessionId);
        $this->cartService->clearCart($cart);

        return $this->successResponse(null, 'Cart cleared.');
    }

    public function sync(Request $request): JsonResponse
    {
        $request->validate([
            'session_id' => ['required', 'string'],
        ]);

        $user = $request->user();
        $userCart = $this->cartService->syncGuestCartToUser($request->input('session_id'), $user);
        $summary = $this->cartService->getCartSummary($userCart);

        return $this->successResponse($summary, 'Guest cart synchronized successfully.');
    }
}
