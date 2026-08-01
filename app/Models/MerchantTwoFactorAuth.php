<?php
// app/Models/MerchantTwoFactorAuth.php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class MerchantTwoFactorAuth extends Model
{
    protected $fillable = [
        'merchant_id',
        'secret',
        'is_enabled',
        'enabled_at',
        'recovery_codes',
    ];

    protected $casts = [
        'is_enabled' => 'boolean',
        'enabled_at' => 'datetime',
    ];

    protected $hidden = [
        'secret',
        'recovery_codes',
    ];

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }

    /**
     * FIX: Mutator encrypts secret when set via fill/create/update.
     *      TwoFactorService must pass RAW secret — mutator handles encryption.
     *      Do NOT pre-encrypt before passing to model.
     */
    public function setSecretAttribute(string $value): void
    {
        // Always encrypt — callers must pass raw secrets
        // Use setRawAttributes(['secret' => ...]) to bypass if already encrypted
        $this->attributes['secret'] = Crypt::encryptString($value);
    }

    // Add method for setting pre-encrypted values
    public function setEncryptedSecret(string $encryptedValue): void
    {
        $this->attributes['secret'] = $encryptedValue;
        $this->save();
    }

    public function getDecryptedSecret(): string
    {
        return Crypt::decryptString($this->secret);
    }

    public function getRecoveryCodes(): array
    {
        if (!$this->recovery_codes) {
            return [];
        }
        try {
            return json_decode(Crypt::decryptString($this->recovery_codes), true) ?? [];
        } catch (\Exception $e) {
            return [];
        }
    }

    public function setRecoveryCodes(array $codes): void
    {
        $this->recovery_codes = Crypt::encryptString(json_encode($codes));
        $this->save();
    }

    public function useRecoveryCode(string $code): bool
    {
        $codes = $this->getRecoveryCodes();
        $key   = array_search($code, $codes);

        if ($key === false) {
            return false;
        }

        unset($codes[$key]);
        $this->setRecoveryCodes(array_values($codes));
        return true;
    }
}