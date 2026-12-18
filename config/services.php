<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // Facebook Pages + Instagram posting (App ID / secret only in the server .env)
    'meta' => [
        'app_id' => env('META_APP_ID'),
        'app_secret' => env('META_APP_SECRET'),
        'config_id' => env('META_CONFIG_ID'), // Facebook Login for Business configuration
        'graph' => env('META_GRAPH_URL', 'https://graph.facebook.com/v21.0'), // tests / local demo may point it elsewhere
    ],

    // WhatsApp Cloud API on the Mega Techzy number (coexistence with the WhatsApp Business app). Token = system user token, only in the server .env
    // Cashfree online payments of bills (keys only in the server .env; an App ID starting with TEST = test mode, no real money).
    // Used before Razorpay when both are set.
    'cashfree' => [
        'app_id' => env('CASHFREE_APP_ID'),
        'secret' => env('CASHFREE_SECRET_KEY'),
        'api' => env('CASHFREE_API_URL'), // only for a local demo; empty = Cashfree's test or live address, by the key
    ],

    // Razorpay online payments of bills (keys only in the server .env; rzp_test_ keys = test mode, no real money)
    'razorpay' => [
        'key_id' => env('RAZORPAY_KEY_ID'),
        'key_secret' => env('RAZORPAY_KEY_SECRET'),
        'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET'),
        'api' => env('RAZORPAY_API_URL', 'https://api.razorpay.com/v1'), // a local demo may point it elsewhere
    ],

    // Shared sales@ mailbox: read over IMAP, sent with the "sales" mailer (config/mail.php); password only in the server .env
    'sales_mail' => [
        'host' => env('SALES_MAIL_HOST', 'mail.megatechzy.com'),
        'imap_port' => (int) env('SALES_MAIL_IMAP_PORT', 993),
        'username' => env('SALES_MAIL_USERNAME'),
        'password' => env('SALES_MAIL_PASSWORD'),
        'name' => env('SALES_MAIL_NAME', 'Mega Techzy Sales'),
    ],

    'whatsapp' => [
        'token' => env('WHATSAPP_TOKEN'),
        'waba_id' => env('WHATSAPP_WABA_ID'),
        'phone_id' => env('WHATSAPP_PHONE_ID'),
        'verify_token' => env('WHATSAPP_VERIFY_TOKEN'), // any long random text, also typed in the Meta webhook settings
        'ai_drafts' => (bool) env('WHATSAPP_AI_DRAFTS', false), // "Write with AI" in the inbox (needs GROQ_API_KEY; sends the chat's last messages to Groq)
        'signup_config_id' => env('WHATSAPP_SIGNUP_CONFIG_ID'), // Login for Business configuration "WhatsApp Embedded Signup" (links the WhatsApp Business app number)
    ],

    // www.megatechzy.com contact form => CRM lead (server to server); same long random text in both sites' .env
    'website_lead' => [
        'token' => env('WEBSITE_LEAD_TOKEN'),
    ],

    // Cloudflare Turnstile on the public /enquiry form (both keys set = on; empty = off)
    'turnstile' => [
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
    ],

    // Google Business Profile (OAuth client of Cloud project megatechzy-workflow; secret only in the server .env)
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'post_media' => env('GBP_POST_MEDIA', 'url'), // url = Google fetches our signed link first; upload = always send the bytes
    ],

    // AI captions (Groq free plan; key only in the server .env)
    'groq' => [
        'key' => env('GROQ_API_KEY'),
        'model' => env('GROQ_MODEL', 'openai/gpt-oss-120b'),
        'url' => 'https://api.groq.com/openai/v1/chat/completions',
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
