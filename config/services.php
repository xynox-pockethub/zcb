<?php
// config/services.php
// Add Tatum section to existing file

return [

    // ... existing services ...

    'tatum' => [
        'api_key'             => env('TATUM_API_KEY'),
        'base_url'            => env('TATUM_BASE_URL', 'https://api.tatum.io'),
        'webhook_hmac_secret' => env('TATUM_WEBHOOK_HMAC_SECRET'),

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