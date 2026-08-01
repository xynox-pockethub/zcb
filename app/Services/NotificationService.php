<?php
// app/Services/NotificationService.php

namespace App\Services;

use App\Models\Merchant;
use App\Models\Notification;
use App\Models\NotificationLog;
use App\Models\MerchantNotificationPreference;
use App\Jobs\SendNotification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class NotificationService
{
    // ═══════════════════════════════════════════════════════════
    // MAIN DISPATCH — Queue email + create in-app notification
    // ═══════════════════════════════════════════════════════════

    /**
     * Send notification to merchant.
     * Creates in-app notification AND queues email (if enabled).
     */
    public function send(
        int    $merchantId,
        string $event,
        string $message,
        array  $data           = [],
        ?string $referenceType = null,
        ?int    $referenceId   = null
    ): void {
        $title = $this->getTitleForEvent($event);

        // Check if merchant wants email for this event
        $merchant   = Merchant::find($merchantId);
        $wantsEmail = $merchant?->notificationPreferences?->wantsEmail($event) ?? true;
        $isMandatory= in_array($event, MerchantNotificationPreference::MANDATORY_TYPES);

        // Create in-app notification
        Notification::forMerchant(
            merchantId:    $merchantId,
            type:          $event,
            title:         $title,
            message:       $message,
            data:          $data,
            referenceType: $referenceType,
            referenceId:   $referenceId,
            emailSent:     false,
            emailSkipped:  !$wantsEmail && !$isMandatory
        );

        // Queue email (if wanted or mandatory)
        if ($wantsEmail || $isMandatory) {
            SendNotification::dispatch($merchantId, $event, $message, $data)
                ->onQueue('notifications');
        }
    }

    // ═══════════════════════════════════════════════════════════
    // SPECIFIC NOTIFICATION METHODS
    // ═══════════════════════════════════════════════════════════

    // ── Welcome Email (on email verification) ─────────────────

    public function sendWelcomeEmail(Merchant $merchant): void
    {
        $message = "Welcome to " . config('app.name') . "!\n\n" .
                   "Dear {$merchant->business_name},\n\n" .
                   "Your account is now active and ready to use.\n\n" .
                   "Account type: " . strtoupper($merchant->account_type) . "\n" .
                   "Email: {$merchant->email}\n\n";

        if ($merchant->isUsdt()) {
            $message .= "You can now:\n" .
                        "  1. Create payment orders via API\n" .
                        "  2. Receive USDT, BNB, TRX, ETH payments\n" .
                        "  3. Set up withdrawal addresses\n" .
                        "  4. Enable 2FA for enhanced security\n\n";
        } else {
            $message .= "Next steps:\n" .
                        "  1. Submit your KYC documents\n" .
                        "  2. Add your bank account\n" .
                        "  3. Enable 2FA for enhanced security\n\n";
        }

        $message .= "Thank you for choosing " . config('app.name') . "!";

        $this->send(
            $merchant->id,
            'welcome',
            $message,
            ['account_type' => $merchant->account_type]
        );
    }

    // ── KYC Submitted Confirmation ────────────────────────────

    public function sendKycSubmittedConfirmation(Merchant $merchant): void
    {
        $slaHours = \App\Models\SystemSetting::get('kyc_review_sla_hours', 48);

        $message = "Dear {$merchant->business_name},\n\n" .
                   "Your KYC documents have been submitted successfully.\n\n" .
                   "Review timeline: within {$slaHours} hours\n\n" .
                   "You will be notified once the review is complete.\n" .
                   "If additional information is needed, we will contact you.\n\n" .
                   "Thank you for your patience.";

        $this->send(
            $merchant->id,
            'kyc_submitted',
            $message,
            ['sla_hours' => $slaHours]
        );
    }

    // ── New IP Login Alert (MANDATORY) ────────────────────────

    public function sendNewIpLoginAlert(
        Merchant $merchant,
        string   $ipAddress,
        string   $userAgent
    ): void {
        $message = "SECURITY ALERT\n\n" .
                   "Dear {$merchant->business_name},\n\n" .
                   "A login to your account was detected from a new IP address.\n\n" .
                   "IP Address: {$ipAddress}\n" .
                   "Device: {$userAgent}\n" .
                   "Time: " . now()->format('Y-m-d H:i:s') . " UTC\n\n" .
                   "If this was you, no action is needed.\n\n" .
                   "If this was NOT you:\n" .
                   "  1. Change your password immediately\n" .
                   "  2. Enable 2FA if not already enabled\n" .
                   "  3. Contact support immediately\n\n" .
                   "This is an automated security notification.";

        $this->send(
            $merchant->id,
            'new_ip_login',
            $message,
            [
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
                'timestamp'  => now()->toIso8601String(),
            ]
        );

        // Also send direct email (mandatory — bypass preferences)
        $this->sendEmailDirect(
            $merchant->email,
            $merchant->business_name,
            'Security Alert: New Login Detected — ' . config('app.name'),
            $message,
            $merchant->id,
            'new_ip_login'
        );
    }

    // ── API Key Rotated (MANDATORY) ───────────────────────────

    public function sendApiKeyRotatedAlert(
        Merchant $merchant,
        string   $keyLabel,
        string   $action      // 'rotated' or 'revoked'
    ): void {
        $message = "SECURITY NOTIFICATION\n\n" .
                   "Dear {$merchant->business_name},\n\n" .
                   "Your API key \"{$keyLabel}\" has been {$action}.\n\n" .
                   "Time: " . now()->format('Y-m-d H:i:s') . " UTC\n" .
                   "IP: " . request()?->ip() . "\n\n";

        if ($action === 'rotated') {
            $message .= "Your old API credentials are no longer valid.\n" .
                        "Please update your integration with the new credentials.\n\n";
        } else {
            $message .= "This key can no longer be used for API requests.\n\n";
        }

        $message .= "If you did not perform this action, contact support immediately.";

        $this->send(
            $merchant->id,
            'api_key_rotated',
            $message,
            [
                'key_label' => $keyLabel,
                'action'    => $action,
                'timestamp' => now()->toIso8601String(),
            ]
        );

        // Mandatory — direct email
        $this->sendEmailDirect(
            $merchant->email,
            $merchant->business_name,
            "API Key {$action} — " . config('app.name'),
            $message,
            $merchant->id,
            'api_key_rotated'
        );
    }

    // ── Password Reset Email (MANDATORY) ─────────────────────

    public function sendPasswordResetEmail(
        Merchant $merchant,
        string   $resetToken
    ): void {
        $resetUrl = url("/merchant/reset-password/{$resetToken}");
        $expiryMinutes = 60;

        $message = "Dear {$merchant->business_name},\n\n" .
                   "We received a password reset request for your account.\n\n" .
                   "Reset link: {$resetUrl}\n\n" .
                   "This link expires in {$expiryMinutes} minutes.\n\n" .
                   "If you did not request this, please ignore this email.\n" .
                   "Your password will remain unchanged.\n\n" .
                   "For security, do not share this link with anyone.";

        // Always send direct — mandatory
        $this->sendEmailDirect(
            $merchant->email,
            $merchant->business_name,
            'Password Reset — ' . config('app.name'),
            $message,
            $merchant->id,
            'password_reset'
        );

        // In-app notification too
        Notification::forMerchant(
            merchantId:    $merchant->id,
            type:          'password_reset',
            title:         'Password Reset Requested',
            message:       'A password reset was requested for your account.',
            data:          ['expires_in_minutes' => $expiryMinutes],
            emailSent:     true
        );
    }

    // ═══════════════════════════════════════════════════════════
    // ADMIN NOTIFICATIONS
    // ═══════════════════════════════════════════════════════════

    /**
     * Send notification to ALL admins (in-app + email).
     */
    public function alertAdmin(string $subject, string $message): void
    {
        // Email to admin alert list
        $adminEmails = config('services.admin.alert_emails', []);

        foreach ($adminEmails as $email) {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) continue;

            try {
                Mail::raw($message, function ($mail) use ($email, $subject) {
                    $mail->to($email)
                        ->subject('[ALERT] ' . $subject)
                        ->from(config('mail.from.address'), config('mail.from.name'));
                });
            } catch (\Exception $e) {
                Log::error("Admin alert email failed to {$email}: " . $e->getMessage());
            }
        }

        // FIX: Use INSERT with multiple rows instead of N separate inserts
        $adminIds = \App\Models\AdminUser::where('is_active', true)
            ->pluck('id');

        if ($adminIds->isEmpty()) {
            return;
        }

        $uuid = \Illuminate\Support\Str::uuid()->toString();
        $now  = now();

        // Build bulk insert data
        $records = $adminIds->map(fn($adminId) => [
            'uuid'           => \Illuminate\Support\Str::uuid()->toString(),
            'recipient_type' => 'admin',
            'recipient_id'   => $adminId,
            'type'           => 'admin_alert',
            'title'          => $subject,
            'message'        => $message,
            'data'           => null,
            'reference_type' => null,
            'reference_id'   => null,
            'is_read'        => false,
            'read_at'        => null,
            'email_sent'     => true,
            'email_skipped'  => false,
            'created_at'     => $now,
        ])->toArray();

        // Single bulk insert instead of N inserts
        \Illuminate\Support\Facades\DB::table('notifications')
            ->insert($records);
    }

    // ═══════════════════════════════════════════════════════════
    // DIRECT EMAIL DELIVERY
    // ═══════════════════════════════════════════════════════════

    public function sendEmail(
        Merchant $merchant,
        string   $event,
        string   $subject,
        string   $body
    ): void {
        $isMandatory = in_array($event, MerchantNotificationPreference::MANDATORY_TYPES);

        if (!$isMandatory && !$merchant->notificationPreferences?->wantsEmail($event)) {
            $this->logSkipped($merchant->id, $merchant->email, $event);
            return;
        }

        $this->deliverEmail(
            $merchant->email, $merchant->business_name,
            $subject, $body, $merchant->id, $event
        );
    }

    public function sendEmailDirect(
        string  $toEmail,
        string  $toName,
        string  $subject,
        string  $body,
        ?int    $merchantId = null,
        string  $event = 'system'
    ): void {
        $this->deliverEmail($toEmail, $toName, $subject, $body, $merchantId, $event);
    }

    // ═══════════════════════════════════════════════════════════
    // INTERNAL
    // ═══════════════════════════════════════════════════════════

    private function deliverEmail(
        string $toEmail,
        string $toName,
        string $subject,
        string $body,
        ?int   $merchantId,
        string $event
    ): void {
        try {
            Mail::raw($body, function ($mail) use ($toEmail, $toName, $subject) {
                $mail->to($toEmail, $toName)
                     ->subject($subject)
                     ->from(config('mail.from.address'), config('mail.from.name'));
            });

            NotificationLog::create([
                'merchant_id' => $merchantId,
                'channel'     => 'email',
                'recipient'   => $toEmail,
                'event_type'  => $event,
                'subject'     => $subject,
                'body'        => $body,
                'status'      => 'sent',
                'provider'    => 'smtp',
            ]);

            // Update in-app notification email_sent flag
            if ($merchantId) {
                Notification::where('recipient_type', 'merchant')
                    ->where('recipient_id', $merchantId)
                    ->where('type', $event)
                    ->where('email_sent', false)
                    ->latest()
                    ->update(['email_sent' => true]);
            }

        } catch (\Exception $e) {
            Log::error("Email delivery failed to {$toEmail}: " . $e->getMessage());

            NotificationLog::create([
                'merchant_id'  => $merchantId,
                'channel'      => 'email',
                'recipient'    => $toEmail,
                'event_type'   => $event,
                'subject'      => $subject,
                'body'         => $body,
                'status'       => 'failed',
                'provider'     => 'smtp',
                'error_message'=> $e->getMessage(),
            ]);
        }
    }

    private function logSkipped(int $merchantId, string $email, string $event): void
    {
        NotificationLog::create([
            'merchant_id' => $merchantId,
            'channel'     => 'email',
            'recipient'   => $email,
            'event_type'  => $event,
            'status'      => 'skipped',
        ]);
    }

    private function getTitleForEvent(string $event): string
    {
        return match ($event) {
            'payment_received'     => 'Payment Received',
            'settlement_credited'  => 'Settlement Credited',
            'payout_completed'     => 'Withdrawal Completed',
            'payout_failed'        => 'Withdrawal Failed',
            'conversion_completed' => 'Conversion Completed',
            'kyc_update'           => 'KYC Status Update',
            'kyc_submitted'        => 'KYC Documents Submitted',
            'security_alert'       => 'Security Alert',
            'new_ip_login'         => 'New Login Detected',
            'api_key_rotated'      => 'API Key Changed',
            'password_reset'       => 'Password Reset',
            'welcome'              => 'Welcome!',
            'low_balance'          => 'Low Balance Alert',
            default                => ucfirst(str_replace('_', ' ', $event)),
        };
    }
}