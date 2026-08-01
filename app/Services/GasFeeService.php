<?php
// app/Services/GasFeeService.php

namespace App\Services;

use App\Models\GasFeeTracker;
use App\Models\GasWallet;
use App\Models\MainWallet;
use App\Models\SystemSetting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GasFeeService
{
    public function __construct(
        private TatumService $tatum
    ) {}

    // ─── Update All Chains ────────────────────────────────────

    public function updateAll(): void
    {
        foreach (['BEP20', 'TRC20', 'ERC20'] as $chain) {
            try {
                $this->updateChain($chain);
            } catch (\Exception $e) {
                Log::error("Gas fee update failed for {$chain}: " . $e->getMessage());
            }
        }
    }

    // ─── Update Single Chain ──────────────────────────────────

    private function updateChain(string $chain): void
    {
        $nativePrice = $this->getNativeTokenPrice($chain);
        $gasData     = $this->getChainGasData($chain);
        $multiplier  = SystemSetting::get('gas_fee_multiplier', 5);

        [$singleHopNative, $singleHopUsdt] = $this->calcSingleHopCost(
            $chain, $gasData, $nativePrice
        );

        GasFeeTracker::updateOrCreate(
            ['chain' => $chain],
            array_merge($gasData, [
                'native_token'           => $this->getNativeToken($chain),
                'native_token_price_usd' => \App\Services\MoneyService::formatToDecimals((string) $nativePrice, 6),
                'single_hop_cost_native' => \App\Services\MoneyService::formatToDecimals((string) $singleHopNative, 8),
                'single_hop_cost_usdt'   => \App\Services\MoneyService::formatToDecimals((string) $singleHopUsdt, 6),
                'five_x_cost_native'     => \App\Services\MoneyService::formatToDecimals(\App\Services\MoneyService::mul((string) $singleHopNative, (string) $multiplier, 8), 8),
                'five_x_cost_usdt'       => \App\Services\MoneyService::formatToDecimals(\App\Services\MoneyService::mul((string) $singleHopUsdt, (string) $multiplier, 6), 6),
            ])
        );

        Log::info("Gas fee updated for {$chain}", [
            'single_hop_usdt' => (string) $singleHopUsdt,
            'five_x_usdt'     => \App\Services\MoneyService::formatToDecimals(\App\Services\MoneyService::mul((string) $singleHopUsdt, (string) $multiplier, 6), 6),
            'native_price'    => (string) $nativePrice,
        ]);
    }

    // ─── Chain Gas Data ───────────────────────────────────────

    private function getChainGasData(string $chain): array
    {
        return match ($chain) {
            'TRC20' => $this->getTronGasData(),
            'BEP20' => $this->getEvmGasData('BEP20'),
            'ERC20' => $this->getEvmGasData('ERC20'),
        };
    }

    private function getEvmGasData(string $chain): array
    {
        try {
            // Use Tatum's estimate endpoint
            // POST /v3/blockchain/estimate  type: TRANSFER_ERC20
            $gasInfo = $this->tatum->getEvmGasInfo($chain);

            return [
                'gas_price_gwei'          => (string) ($gasInfo['gas_price'] ?? '5'),
                'gas_limit_usdt_transfer' => (int) $gasInfo['gas_limit'],
                'energy_required'         => null,
                'bandwidth_required'      => null,
                'trx_per_energy'          => null,
            ];
        } catch (\Exception $e) {
            // Fallback to external gas APIs
            $gasPrice = $chain === 'BEP20'
                ? $this->fetchBscGasPrice()
                : $this->fetchEthGasPrice();

            return [
                'gas_price_gwei'          => $gasPrice,
                'gas_limit_usdt_transfer' => 65000,
                'energy_required'         => null,
                'bandwidth_required'      => null,
                'trx_per_energy'          => null,
            ];
        }
    }

    private function getTronGasData(): array
    {
        // TRON uses energy/bandwidth model — no simple gasPrice
        // feeLimit approach: set safe fixed max (100 TRX) per tx
        // Actual fees tracked from confirmed tx receipts
        // See: docs.tatum.io/docs/estimate-fee-and-feelimit-for-trx-trc10-and-trc20

        try {
            $gasWallet = GasWallet::where('chain', 'TRC20')
                ->where('is_active', true)
                ->first();

            $energyInfo = $gasWallet
                ? $this->tatum->getTronEnergyInfo($gasWallet->address)
                : [];
        } catch (\Exception $e) {
            $energyInfo = [];
        }

        return [
            'gas_price_gwei'          => null,
            'gas_limit_usdt_transfer' => 0,
            'energy_required'         => $energyInfo['energy_required'] ?? 14895,
            'bandwidth_required'      => $energyInfo['bandwidth_required'] ?? 268,
            'trx_per_energy'          => $energyInfo['trx_per_energy'] ?? 0.00042,
        ];
    }

    // ─── Cost Calculation ─────────────────────────────────────

    private function calcSingleHopCost(
        string $chain,
        array  $gasData,
        string $nativePrice
    ): array {
        return match ($chain) {
            'TRC20' => $this->calcTronCost($gasData, $nativePrice),
            'BEP20',
            'ERC20' => $this->calcEvmCost($gasData, $nativePrice),
        };
    }

    private function calcTronCost(array $data, $trxPrice): array
    {
        $trxPerEnergy   = $data['trx_per_energy'] ?? 0.00042;
        $energyRequired = $data['energy_required'] ?? 14895;
        $bandwidth      = $data['bandwidth_required'] ?? 268;

        // Energy cost + bandwidth cost using MoneyService
        $energyCostTrx = \App\Services\MoneyService::mul((string) $energyRequired, (string) $trxPerEnergy, 8);
        $bandwidthCostTrx = \App\Services\MoneyService::mul((string) $bandwidth, '0.001', 8); // ~0.001 TRX per byte

        $totalTrx = \App\Services\MoneyService::add($energyCostTrx, $bandwidthCostTrx, 8);
        $totalUsdt = \App\Services\MoneyService::mul($totalTrx, (string) $trxPrice, 6);

        return [$totalTrx, $totalUsdt];
    }

    private function calcEvmCost(array $data, $nativePrice): array
    {
        $gasPriceGwei = $data['gas_price_gwei'] ?? 5;
        $gasLimit     = $data['gas_limit_usdt_transfer'] ?? 65000;

        // Native cost = gasPrice (gwei) × gasLimit / 1e9 using MoneyService
        $nativeCost = \App\Services\MoneyService::div(\App\Services\MoneyService::mul((string) $gasPriceGwei, (string) $gasLimit, 12), '1000000000', 12);
        $usdtCost   = \App\Services\MoneyService::mul($nativeCost, (string) $nativePrice, 6);

        return [$nativeCost, $usdtCost];
    }

    // ─── Native Token Prices ──────────────────────────────────

    private function getNativeTokenPrice(string $chain): string
    {
        $coinId = match ($chain) {
            'TRC20' => 'tron',
            'BEP20' => 'binancecoin',
            'ERC20' => 'ethereum',
        };

        try {
            $response = Http::timeout(10)->get(
                'https://api.coingecko.com/api/v3/simple/price',
                ['ids' => $coinId, 'vs_currencies' => 'usd']
            );

            $price = $response->json("{$coinId}.usd") ?? 0;
            return \App\Services\MoneyService::formatToDecimals((string) $price, 6);

        } catch (\Exception $e) {
            Log::warning("CoinGecko price fetch failed for {$coinId}: " . $e->getMessage());

            // Return cached value from GasFeeTracker (formatted string)
            $cached = GasFeeTracker::where('chain', $chain)
                ->value('native_token_price_usd');
            return \App\Services\MoneyService::formatToDecimals((string) ($cached ?? 1.0), 6);
        }
    }

    // ─── External Gas APIs (fallback) ────────────────────────

    private function fetchBscGasPrice(): string
    {
        try {
            $response = Http::timeout(10)->get('https://api.bscscan.com/api', [
                'module' => 'gastracker',
                'action' => 'gasoracle',
                'apikey' => config('services.bscscan.api_key'),
            ]);
            $price = $response->json('result.SafeGasPrice') ?? 5;
            return (string) $price;
        } catch (\Exception $e) {
            return '5';
        }
    }

    private function fetchEthGasPrice(): string
    {
        try {
            $response = Http::timeout(10)->get('https://api.etherscan.io/api', [
                'module' => 'gastracker',
                'action' => 'gasoracle',
                'apikey' => config('services.etherscan.api_key'),
            ]);
            $price = $response->json('result.SafeGasPrice') ?? 20;
            return (string) $price;
        } catch (\Exception $e) {
            return '20';
        }
    }

    // ─── Helpers ──────────────────────────────────────────────

    private function getNativeToken(string $chain): string
    {
        return match ($chain) {
            'TRC20' => 'TRX',
            'BEP20' => 'BNB',
            'ERC20' => 'ETH',
        };
    }
}