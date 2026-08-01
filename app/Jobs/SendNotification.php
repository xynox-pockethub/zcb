<?php
// app/Jobs/SendNotification.php
// SMS removed — email only

namespace App\Jobs;

use App\Models\Merchant;
use App\Services\NotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SendNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 3;
    public int $timeout = 30;

    private array $templates = [
        'payment_received' => [
            'subject' => 'Payment Received',
            'view'    => 'emails.payment_received',
        ],
        'settlement_credited' => [
            'subject' => 'Settlement Credited to Your Wallet',
            'view'    => 'emails.settlement_credited',
        ],
        'payout_completed' => [
            'subject' => 'Withdrawal Completed',
            'view'    => 'emails.payout_completed',
        ],
        'payout_failed' => [
            'subject' => 'Withdrawal Failed',
            'view'    => 'emails.payout_failed',
        ],
        'conversion_completed' => [
            'subject' => 'Conversion Completed',
            'view'    => 'emails.conversion_completed',
        ],
        'kyc_update' => [
            'subject' => 'KYC Status Update',
            'view'    => 'emails.kyc_update',
        ],
        'security_alert' => [
            'subject' => 'Security Alert',
            'view'    => 'emails.security_alert',
        ],
        'low_balance' => [
            'subject' => 'Low Balance Alert',
            'view'    => 'emails.low_balance',
        ],
        
        'welcome' => [
            'subject' => 'Welcome to Our Service',
            'view'    => 'emails.welcome',
        ],
        'kyc_submitted' => [
            'subject' => 'KYC Documents Received',
            'view'    => 'emails.kyc_submitted',
        ],
        'new_ip_login' => [
            'subject' => 'Security Alert: New Login Detected',
            'view'    => 'emails.new_ip_login',
        ],
        'api_key_rotated' => [
            'subject' => 'API Key Changed',
            'view'    => 'emails.api_key_rotated',
        ],
    ];

    public function __construct(
        private int    $merchantId,
        private string $event,
        private string $message,
        private array  $data = []
    ) {}

    public function handle(NotificationService $notificationService): void
    {
        $merchant = Merchant::find($this->merchantId);

        if (!$merchant) {
            Log::warning("SendNotification: Merchant #{$this->merchantId} not found");
            return;
        }

        $template = $this->templates[$this->event] ?? null;

        if (!$template) {
            Log::warning("SendNotification: Unknown event '{$this->event}'");
            return;
        }

        $subject = $template['subject'];
        $body    = $this->buildBody($template['view'], $merchant);

        $notificationService->sendEmail($merchant, $this->event, $subject, $body);
    }

    private function buildBody(string $view, Merchant $merchant): string
    {
        try {
            return view($view, array_merge($this->data, [
                'merchant' => $merchant,
                'message'  => $this->message,
            ]))->render();
        } catch (\Exception $e) {
            // Plain text fallback if blade view not found
            return "Dear {$merchant->business_name},\n\n{$this->message}\n\nThank you.";
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::error("SendNotification job failed", [
            'merchant_id' => $this->merchantId,
            'event'       => $this->event,
            'error'       => $exception->getMessage(),
        ]);
    }

    public function backoff(): array
    {
        return [30, 60, 120];
    }
}