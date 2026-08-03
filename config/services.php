<?php
// config/services.php
// Add Tatum section to existing file

return [

    // ... existing services ...

    'tatum' => [
        'api_key'             => env('TATUM_API_KEY'),
        'base_url'            => env('TATUM_BASE_URL', 'https://api.tatum.io'),
        'webhook_hmac_secret' => env('TATUM_WEBHOOK_HMAC_SECRET'),
        'webhook_template'    => env('TATUM_WEBHOOK_TEMPLATE', 'legacy'), // switch to enriched only after sandbox payload capture
        'gateway_finality'    => env('TATUM_GATEWAY_FINALITY', 'confirmed'),
        'treasury_finality'   => env('TATUM_TREASURY_FINALITY', 'final'),

        // IP address(es) of your KMS server (comma-separated)
        // KMS daemon calls GET /kms-approve/{txId} from this IP
        // Leave empty in local dev (allows all IPs)
        // MUST be set in production
        'kms_server_ips'      => env('TATUM_KMS_SERVER_IPS', ''),

        // USDT contract addresses
        'trc20_usdt_contract' => env('TATUM_TRC20_USDT', 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t'),
        'bep20_usdt_contract' => env('TATUM_BEP20_USDT', '0x55d398326f99059fF775485246999027B3197955'),
        'erc20_usdt_contract' => env('TATUM_ERC20_USDT', '0xdAC17F958D2ee523a2206206994597C13D831ec7'),

        // Used for fee estimation
        'gas_wallet_bep20'    => env('TATUM_GAS_WALLET_BEP20'),
        'gas_wallet_trc20'    => env('TATUM_GAS_WALLET_TRC20'),
        'gas_wallet_erc20'    => env('TATUM_GAS_WALLET_ERC20'),
        'main_wallet_bep20'   => env('TATUM_MAIN_WALLET_BEP20'),
        'main_wallet_trc20'   => env('TATUM_MAIN_WALLET_TRC20'),
        'main_wallet_erc20'   => env('TATUM_MAIN_WALLET_ERC20'),
    ],

    // Indpay credentials are server-side only. Never expose these in browser code,
    // merchant API responses, logs, or committed files.
    'indpay' => [
        'base_url'            => env('INDPAY_BASE_URL', 'https://merchant.indpay.in.net'),
        'user_token'          => env('INDPAY_USER_TOKEN'),
        'api_password'        => env('INDPAY_API_PASSWORD'),
        'merchant_id'         => env('INDPAY_MERCHANT_ID'),
        'merchant_secret_key' => env('INDPAY_MERCHANT_SECRET_KEY'),
        'wallet_id'           => env('INDPAY_WALLET_ID'),
        'transaction_pin'     => env('INDPAY_TRANSACTION_PIN'),
        'return_url'          => env('INDPAY_RETURN_URL'),
        'webhook_url'         => env('INDPAY_WEBHOOK_URL'),
        'payin_intent_url'    => env('INDPAY_PAYIN_INTENT_URL', 'https://merchant.indpay.in.net/payin_intent_link.php'),
        'payin_status_url'    => env('INDPAY_PAYIN_STATUS_URL', 'https://merchant.indpay.in.net/payin_status_intent.php'),
        'payout_url'          => env('INDPAY_PAYOUT_URL', 'https://merchant.indpay.in.net/payout_root_2.php'),
        'payout_status_url'   => env('INDPAY_PAYOUT_STATUS_URL', 'https://merchant.indpay.in.net/payout_root_2_status.php'),
        'balance_url'         => env('INDPAY_BALANCE_URL', 'https://merchant.indpay.in.net/balance.php'),
        'connect_timeout'     => env('INDPAY_CONNECT_TIMEOUT', 10),
        'timeout'             => env('INDPAY_TIMEOUT', 30),
    ],

    'bscscan' => [
        'api_key' => env('BSCSCAN_API_KEY'),
    ],

    'etherscan' => [
        'api_key' => env('ETHERSCAN_API_KEY'),
    ],

    'admin' => [
        'alert_emails' => explode(',', env('ADMIN_ALERT_EMAILS', '')),
    ],

    'sms' => [
        'provider' => env('SMS_PROVIDER', 'msg91'),
    ],

    'msg91' => [
        'auth_key'    => env('MSG91_AUTH_KEY'),
        'template_id' => env('MSG91_TEMPLATE_ID'),
    ],

    'twilio' => [
        'account_sid' => env('TWILIO_ACCOUNT_SID'),
        'auth_token'  => env('TWILIO_AUTH_TOKEN'),
        'from'        => env('TWILIO_FROM'),
    ],
];