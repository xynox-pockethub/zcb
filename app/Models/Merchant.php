<?php
// app/Models/Merchant.php
// Changes: remove phone_verified_at, isPhoneVerified(), phone OTP references

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Merchant extends Authenticatable
{
    use Notifiable, SoftDeletes, HasFactory;

    protected $fillable = [
        'uuid',
        'account_type',
        'business_name',
        'email',
        'email_verified_at',
        'phone',               // kept for display only
        'password',
        'country',
        'timezone',
        'status',
        'suspension_reason',
        'suspended_at',
        'suspended_by',
        'fee_inr_in_inr_out',
        'fee_usdt_in_usdt_out',
        'webhook_url',
        'webhook_secret',
        'last_login_at',
        'last_login_ip',
        'known_ips',
        'password_reset_token',
        'password_reset_expires_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'webhook_secret',
        'password_reset_token',
    ];

    protected $casts = [
        'email_verified_at'    => 'datetime',
        'suspended_at'         => 'datetime',
        'last_login_at'        => 'datetime',
        'fee_inr_in_inr_out'   => 'decimal:4',
        'fee_usdt_in_usdt_out' => 'decimal:4',
        'known_ips'                    => 'array',
        'password_reset_expires_at'    => 'datetime',
    ];

    // ─── Relationships ────────────────────────────────────────

    public function emailVerifications()
    {
        return $this->hasMany(MerchantEmailVerification::class);
    }

    public function twoFactorAuth()
    {
        return $this->hasOne(MerchantTwoFactorAuth::class);
    }

    public function loginHistory()
    {
        return $this->hasMany(MerchantLoginHistory::class);
    }

    public function kyc()
    {
        return $this->hasOne(MerchantKyc::class);
    }

    public function kycDocuments()
    {
        return $this->hasMany(MerchantKycDocument::class);
    }

    public function bankAccounts()
    {
        return $this->hasMany(MerchantBankAccount::class);
    }

    public function withdrawalAddresses()
    {
        return $this->hasMany(MerchantWithdrawalAddress::class);
    }

    public function apiKeys()
    {
        return $this->hasMany(MerchantApiKey::class);
    }

    public function webhooks()
    {
        return $this->hasMany(MerchantWebhook::class);
    }

    public function notificationPreferences()
    {
        return $this->hasOne(MerchantNotificationPreference::class);
    }

    public function payoutSettings()
    {
        return $this->hasOne(MerchantPayoutSetting::class);
    }

    public function exchangeConfig()
    {
        return $this->hasOne(MerchantExchangeConfig::class);
    }

    public function settlementTiming()
    {
        return $this->hasMany(MerchantSettlementTiming::class);
    }

    public function settlementWallet()
    {
        return $this->hasOne(MerchantSettlementWallet::class);
    }

    public function mainWalletAssignments()
    {
        return $this->hasMany(MerchantMainWalletAssignment::class);
    }

    public function paymentOrders()
    {
        return $this->hasMany(PaymentOrder::class);
    }

    public function payouts()
    {
        return $this->hasMany(Payout::class);
    }

    public function conversions()
    {
        return $this->hasMany(Conversion::class);
    }

    public function walletLedger()
    {
        return $this->hasMany(SettlementWalletLedger::class);
    }

    public function creditQueue()
    {
        return $this->hasMany(CreditQueue::class);
    }

    // ─── Status Helpers ───────────────────────────────────────

    public function isUsdt(): bool
    {
        return $this->account_type === 'usdt';
    }

    public function isInr(): bool
    {
        return $this->account_type === 'inr';
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function isEmailVerified(): bool
    {
        return !is_null($this->email_verified_at);
    }

    public function isPhoneVerified(): bool
    {
        return false;
    }

    public function isKycApproved(): bool
    {
        return $this->kyc?->status === 'approved';
    }

    public function hasTwoFactor(): bool
    {
        return $this->twoFactorAuth?->is_enabled === true;
    }

    // ─── Account Ready Check ──────────────────────────────────

    /**
     * Account is ready to use when:
     * - Email verified
     * - Status active
     * USDT: immediately after email verify
     * INR:  also needs KYC approved
     */
    public function isReady(): bool
    {
        if (!$this->isEmailVerified() || !$this->isActive()) {
            return false;
        }

        if ($this->isInr() && !$this->isKycApproved()) {
            return false;
        }

        return true;
    }

    // ─── Other Helpers ────────────────────────────────────────

    public function getPrimaryBankAccount()
    {
        return $this->bankAccounts()
                    ->where('is_primary', true)
                    ->where('is_verified', true)
                    ->where('is_active', true)
                    ->first();
    }

    public function getPrimaryWithdrawalAddress(string $chain)
    {
        return $this->withdrawalAddresses()
                    ->where('chain', $chain)
                    ->where('is_primary', true)
                    ->where('is_verified', true)
                    ->where('is_active', true)
                    ->whereNull('deleted_at')
                    ->where('available_after', '<=', now())
                    ->first();
    }

    public function getMainWalletForChain(string $chain)
    {
        return $this->mainWalletAssignments()
                    ->where('chain', $chain)
                    ->where('is_active', true)
                    ->with('mainWallet')
                    ->first()
                    ?->mainWallet;
    }

    public function getFeeForService(): float
    {
        return $this->isUsdt()
            ? (float) $this->fee_usdt_in_usdt_out
            : (float) $this->fee_inr_in_inr_out;
    }
}