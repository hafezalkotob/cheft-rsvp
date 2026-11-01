<?php

return [
    'timezone' => env('RSVP_TIMEZONE', 'Asia/Tehran'),
    'otp_message' => env('RSVP_OTP_MESSAGE', 'otp'),
    'queue' => env('RSVP_QUEUE', 'default'),
    'otp_seconds' => 180,
    'reception_session_minutes' => 5,
    'messages' => [
        'rsvp_printed_delivery' => [
            'provider' => env('RSVP_SMS_PROVIDER', 'smsir'),
            'patterns' => [
                'smsir' => ['id' => env('SMSIR_RSVP_PRINTED_DELIVERY_TEMPLATE_ID'), 'parameters' => ['event' => 'EVENT', 'link' => 'LINK']],
                'iranpayamak' => ['id' => env('IRANPAYAMAK_RSVP_PRINTED_DELIVERY_PATTERN_CODE'), 'parameters' => ['event' => 'event', 'link' => 'link']],
            ],
        ],
        'rsvp_digital_invitation' => [
            'provider' => env('RSVP_SMS_PROVIDER', 'smsir'),
            'patterns' => [
                'smsir' => ['id' => env('SMSIR_RSVP_DIGITAL_INVITATION_TEMPLATE_ID'), 'parameters' => ['event' => 'EVENT', 'link' => 'LINK', 'catalog' => 'CATALOG']],
                'iranpayamak' => ['id' => env('IRANPAYAMAK_RSVP_DIGITAL_INVITATION_PATTERN_CODE'), 'parameters' => ['event' => 'event', 'link' => 'link', 'catalog' => 'catalog']],
            ],
        ],
        'rsvp_notice_invitation' => [
            'provider' => env('RSVP_SMS_PROVIDER', 'smsir'),
            'patterns' => [
                'smsir' => ['id' => env('SMSIR_RSVP_NOTICE_INVITATION_TEMPLATE_ID'), 'parameters' => ['event' => 'EVENT', 'link' => 'LINK']],
                'iranpayamak' => ['id' => env('IRANPAYAMAK_RSVP_NOTICE_INVITATION_PATTERN_CODE'), 'parameters' => ['event' => 'event', 'link' => 'link']],
            ],
        ],
        'rsvp_invitation' => [
            'provider' => env('RSVP_SMS_PROVIDER', 'smsir'),
            'patterns' => [
                'smsir' => ['id' => env('SMSIR_RSVP_INVITATION_TEMPLATE_ID'), 'parameters' => ['event' => 'EVENT', 'link' => 'LINK']],
                'iranpayamak' => ['id' => env('IRANPAYAMAK_RSVP_INVITATION_PATTERN_CODE'), 'parameters' => ['event' => 'event', 'link' => 'link']],
            ],
        ],
        'rsvp_confirmation' => [
            'provider' => env('RSVP_SMS_PROVIDER', 'smsir'),
            'patterns' => [
                'smsir' => ['id' => env('SMSIR_RSVP_CONFIRMATION_TEMPLATE_ID'), 'parameters' => ['event' => 'EVENT', 'link' => 'LINK', 'code' => 'CODE']],
                'iranpayamak' => ['id' => env('IRANPAYAMAK_RSVP_CONFIRMATION_PATTERN_CODE'), 'parameters' => ['event' => 'event', 'link' => 'link', 'code' => 'code']],
            ],
        ],
    ],
];
