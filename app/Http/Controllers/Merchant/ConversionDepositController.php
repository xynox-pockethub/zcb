<?php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Services\ConversionDepositService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConversionDepositController extends Controller
{
    public function __construct(private ConversionDepositService $deposits) {}

    /**
     * Merchant self-deposit intent for crypto -> INR conversion.
     * Address allocation is intentionally performed by the subsequent HD-address
     * allocator; this endpoint never accepts a merchant supplied deposit address.
     */
    public function create(Request $request): JsonResponse
    {
        $request->validate([
            'asset' => ['required', 'in:USDT,BNB,TRX,ETH'],
            'chain' => ['required', 'in:ERC20,BEP20,TRC20'],
            'expected_amount' => ['nullable', 'numeric', 'gt:0'],
        ]);
        $map = ['USDT' => ['ERC20','BEP20','TRC20'], 'BNB' => ['BEP20'], 'TRX' => ['TRC20'], 'ETH' => ['ERC20']];
        if (!in_array($request->chain, $map[$request->asset], true)) {
            return response()->json(['success' => false, 'error' => ['code' => 'INVALID_ASSET_CHAIN', 'message' => 'Selected asset is not valid on this chain']], 422);
        }
        $merchant = $request->attributes->get('merchant');
        $intent = $this->deposits->createIntent($merchant, $request->asset, $request->chain, $request->expected_amount);
        return response()->json(['success' => true, 'data' => [
            'deposit_id' => $intent->uuid,
            'asset' => $intent->asset,
            'chain' => $intent->chain,
            'asset_key' => $intent->asset_key,
            'expected_amount' => $intent->expected_amount,
            'status' => $intent->status,
            'expires_at' => $intent->expires_at,
        ]], 201);
    }
}
