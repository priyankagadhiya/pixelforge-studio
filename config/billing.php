<?php

/*
 * Dollar amounts here are exact decimal strings (never floats); App\Billing\BillingSettings
 * turns them into Money. Each env() default is the value in .env.example. A key that is
 * present but empty (KEY=) is read as an empty string, not as the default, so leave the key
 * out or give it a value.
 */
return [

    /*
    | What a new account starts with. Also what a reviewer can spend before buying demo credits.
    */
    'starting_balance' => env('BILLING_STARTING_BALANCE', '0.10'),

    /*
    | Demo credits. Nothing is paid for them: the purchase only writes a ledger entry,
    | and it is capped because the credit it hands out is spent on a real Pixelforge account.
    */
    'purchase' => [
        'packs' => ['0.05', '0.10', '0.25'],
        'daily_cap' => env('BILLING_DAILY_PURCHASE_CAP', '0.50'),
        'window_hours' => 24,
        'per_minute' => 5,
    ],

    /*
    | The most a generation can charge, worked out from the Pixelforge docs
    | (https://pixelforge.promptedit.dev/docs, "Pricing and token usage"):
    |
    | - output tokens are fixed per size and quality;
    | - reasoning tokens vary, between a minimum and the maximum used here;
    | - the prompt counts ceil(characters / 4) tokens, up to 15% more than estimated, so a
    |   4,000 character prompt is at most 1,150 tokens;
    | - every reference image is exactly 765 tokens.
    |
    | The estimate prices that worst case with PriceCalculator, so the charge is nearly
    | always below it. These are the rates in force when this was written; each generation
    | is billed at its own rates, so a rate rise can still push a charge above the estimate.
    */
    'estimate' => [
        'rates' => [
            'input_text_tokens' => '5.00',
            'input_image_tokens' => '10.00',
            'output_tokens' => '40.00',
            'reasoning_tokens' => '12.50',
        ],
        'prompt_tokens' => 1150,
        'tokens_per_reference_image' => 765,
        'output_tokens' => [
            '1024x1024' => ['low' => 280, 'medium' => 1100, 'high' => 4300],
            '1536x1024' => ['low' => 420, 'medium' => 1650, 'high' => 6450],
            '1024x1536' => ['low' => 420, 'medium' => 1650, 'high' => 6450],
        ],
        'max_reasoning_tokens' => ['low' => 500, 'medium' => 2000, 'high' => 8000],
    ],

];
