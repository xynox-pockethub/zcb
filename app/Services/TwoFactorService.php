<?php
// app/Services/TwoFactorService.php

namespace App\Services;

use App\Models\Merchant;
use App\Models\MerchantTwoFactorAuth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

class TwoFactorService
{
    private Google2FA $google2fa;

    public function __construct()
    {
        $this->google2fa = new Google2FA();
    }

    // ─── Secret Generation ────────────────────────────────────

    public function generateSecret(): string
    {
        return $this->google2fa->generateSecretKey(32);
    }

    // ─── QR Code ─────────────────────────────────────────────

    public function getQrCodeUrl(Merchant $merchant, string $secret): string
    {
        return $this->google2fa->getQRCodeUrl(
            config('app.name'),
            $merchant->email,
            $secret
        );
    }

    public function generateQrCodeSvg(string $qrCodeUrl): string
    {
        $renderer = new ImageRenderer(
            new RendererStyle(300),
            new SvgImageBackEnd()
        );

        $writer = new Writer($renderer);
        $svg    = $writer->writeString($qrCodeUrl);

        return base64_encode($svg);
    }

    // ─── Setup Flow ───────────────────────────────────────────

    /**
     * FIX: Store secret in Cache instead of session.
     *      Session is device-specific — using cache with merchant ID
     *      key is more reliable and works across devices.
     *      TTL = 10 minutes (enough time to scan and confirm).
     */
    public function getSetupData(Merchant $merchant): array
    {
        $secret    = $this->generateSecret();
        $qrCodeUrl = $this->getQrCodeUrl($merchant, $secret);
        $qrCodeSvg = $this->generateQrCodeSvg($qrCodeUrl);

        // FIX: Store in cache (not session) with short TTL
        Cache::put(
            "2fa_setup:{$merchant->id}",
            $secret,
            now()->addMinutes(10)
        );

        return [
            'secret'        => $secret,
            'qr_code_url'   => $qrCodeUrl,
            'qr_code_image' => 'data:image/svg+xml;base64,' . $qrCodeSvg,
            'manual_entry'  => $this->formatSecretForDisplay($secret),
        ];
    }

    private function formatSecretForDisplay(string $secret): string
    {
        return implode(' ', str_split($secret, 4));
    }

    // ─── Enable 2FA ───────────────────────────────────────────

    /**
     * FIX: Removed double-encryption bug.
     *      Previous code called Crypt::encryptString() before storing,
     *      but MerchantTwoFactorAuth has setSecretAttribute() mutator
     *      that also encrypts — causing double encryption.
     *      Fix: Pass raw secret, let mutator handle encryption.
     *
     * FIX: Use cache instead of session for setup secret.
     */
    public function enable(Merchant $merchant, string $code): ?array
    {
        // FIX: Get from cache not session
        $secret = Cache::get("2fa_setup:{$merchant->id}");

        if (!$secret) {
            return null;
        }

        $valid = $this->google2fa->verifyKey($secret, $code, 1);

        if (!$valid) {
            return null;
        }

        $recoveryCodes = $this->generateRecoveryCodes();

        $twoFa = MerchantTwoFactorAuth::where('merchant_id', $merchant->id)->first();

        // FIX: Pass raw $secret — mutator encrypts it
        //      Pass raw json_encode($recoveryCodes) then encrypt manually
        //      because recovery_codes does NOT have a mutator
        $data = [
            'secret'         => $secret,  // mutator will encrypt
            'is_enabled'     => true,
            'enabled_at'     => now(),
            'recovery_codes' => Crypt::encryptString(json_encode($recoveryCodes)),
        ];

        if ($twoFa) {
            // Use updateQuietly to bypass events, but still need to handle mutator
            $twoFa->secret     = $secret;        // triggers mutator once = correct
            $twoFa->is_enabled = true;
            $twoFa->enabled_at = now();
            $twoFa->recovery_codes = Crypt::encryptString(json_encode($recoveryCodes));
            $twoFa->save();
        } else {
            MerchantTwoFactorAuth::create(
                array_merge(['merchant_id' => $merchant->id], $data)
            );
        }

        // FIX: Clear cache not session
        Cache::forget("2fa_setup:{$merchant->id}");
        Cache::forget("2fa_fails:{$merchant->id}");

        return $recoveryCodes;
    }

    // ─── Verify Code ──────────────────────────────────────────

    /**
     * FIX: Use getDecryptedSecret() from model to avoid
     *      double-decryption issues with mutator.
     */
    public function verify(Merchant $merchant, string $code): bool
    {
        $twoFa = $merchant->twoFactorAuth;

        if (!$twoFa || !$twoFa->is_enabled) {
            return false;
        }

        $failKey = "2fa_fails:{$merchant->id}";
        $fails   = Cache::get($failKey, 0);

        if ($fails >= 5) {
            return false;
        }

        try {
            // FIX: Use model method which handles decryption correctly
            $secret = $twoFa->getDecryptedSecret();
        } catch (\Exception $e) {
            Log::error("2FA secret decryption failed for merchant #{$merchant->id}: " . $e->getMessage());
            return false;
        }

        $valid = $this->google2fa->verifyKey($secret, $code, 1);

        if (!$valid) {
            Cache::put($failKey, $fails + 1, now()->addMinutes(15));
            return false;
        }

        Cache::forget($failKey);
        return true;
    }

    // ─── Disable 2FA ──────────────────────────────────────────

    public function disable(Merchant $merchant, string $code): bool
    {
        if (!$this->verify($merchant, $code)) {
            return false;
        }

        $merchant->twoFactorAuth->update([
            'is_enabled'     => false,
            'enabled_at'     => null,
            'recovery_codes' => null,
        ]);

        Cache::forget("2fa_fails:{$merchant->id}");
        Cache::forget("2fa_setup:{$merchant->id}");

        return true;
    }

    // ─── Recovery Codes ───────────────────────────────────────

    public function generateRecoveryCodes(): array
    {
        $codes = [];
        for ($i = 0; $i < 8; $i++) {
            $codes[] = strtoupper(Str::random(4)) . '-' . strtoupper(Str::random(4));
        }
        return $codes;
    }

    public function verifyRecoveryCode(Merchant $merchant, string $code): bool
    {
        $twoFa = $merchant->twoFactorAuth;

        if (!$twoFa || !$twoFa->recovery_codes) {
            return false;
        }

        try {
            $codes = json_decode(
                Crypt::decryptString($twoFa->recovery_codes),
                true
            );
        } catch (\Exception $e) {
            return false;
        }

        $inputCode = strtoupper(str_replace([' ', '-'], '', $code));

        $foundKey = null;
        foreach ($codes as $key => $storedCode) {
            $normalized = strtoupper(str_replace([' ', '-'], '', $storedCode));
            if (hash_equals($normalized, $inputCode)) {
                $foundKey = $key;
                break;
            }
        }

        if ($foundKey === null) {
            return false;
        }

        unset($codes[$foundKey]);

        $twoFa->update([
            'recovery_codes' => Crypt::encryptString(json_encode(array_values($codes))),
        ]);

        return true;
    }

    public function regenerateRecoveryCodes(Merchant $merchant, string $code): ?array
    {
        if (!$this->verify($merchant, $code)) {
            return null;
        }

        $newCodes = $this->generateRecoveryCodes();

        $merchant->twoFactorAuth->update([
            'recovery_codes' => Crypt::encryptString(json_encode($newCodes)),
        ]);

        return $newCodes;
    }

    public function getRemainingCodesCount(Merchant $merchant): int
    {
        $twoFa = $merchant->twoFactorAuth;

        if (!$twoFa || !$twoFa->recovery_codes) {
            return 0;
        }

        try {
            $codes = json_decode(
                Crypt::decryptString($twoFa->recovery_codes),
                true
            );
            return is_array($codes) ? count($codes) : 0;
        } catch (\Exception $e) {
            return 0;
        }
    }

    // ─── Lock Status ──────────────────────────────────────────

    public function isLocked(Merchant $merchant): bool
    {
        return Cache::get("2fa_fails:{$merchant->id}", 0) >= 5;
    }

    /**
     * FIX: Safe TTL check that works on any cache driver.
     *      Previous code called connection()->ttl() which only
     *      works on Redis and throws on other drivers.
     */
    public function lockRemainingSeconds(Merchant $merchant): int
    {
        if (!$this->isLocked($merchant)) {
            return 0;
        }

        try {
            $store = Cache::getStore();
            if ($store instanceof \Illuminate\Cache\RedisStore) {
                $ttl = $store->connection()
                             ->ttl(config('cache.prefix') . ':' . "2fa_fails:{$merchant->id}");
                return max(0, (int) $ttl);
            }
        } catch (\Exception $e) {
            // Fallback
        }

        // Generic fallback: return 15 minutes in seconds
        return 900;
    }

    public function clearLock(Merchant $merchant): void
    {
        Cache::forget("2fa_fails:{$merchant->id}");
    }
}