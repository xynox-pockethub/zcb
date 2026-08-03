<?php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Services\ConversionDepositService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

use App\Services\WalletService;

class ConversionDepositController extends Controller
{
    public function __construct(
        private ConversionDepositService $deposits,
        private WalletService $walletService
    ) {}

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
        // 1) Create conversion intent record
        $intent = $this->deposits->createIntent($merchant, $request->asset, $request->chain, $request->expected_amount);

        // 2) Allocate an HD deposit address immediately and attach to the intent
        //    This performs the atomic hd_index reservation + external derive/subscribe
        try {
            $hdAddress = $this->walletService->allocateHdAddressForConversion($intent);
            $intent->refresh();
        } catch (\Throwable $e) {
            // Allocation failed — keep intent but report error to client
            \Log::error('Conversion deposit HD address allocation failed', ['intent_id' => $intent->id, 'error' => $e->getMessage()]);
            return response()->json(['success' => false, 'error' => ['code' => 'ADDRESS_ALLOCATION_FAILED', 'message' => 'Could not allocate deposit address']], 503);
        }

        return response()->json(['success' => true, 'data' => [
            'deposit_id' => $intent->uuid,
            'asset' => $intent->asset,
            'chain' => $intent->chain,
            'asset_key' => $intent->asset_key,
            'expected_amount' => $intent->expected_amount,
            'deposit_address' => $intent->deposit_address,
            'status' => $intent->status,
            'expires_at' => $intent->expires_at,
        ]], 201);
    }
}
