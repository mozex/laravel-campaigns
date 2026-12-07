<?php

declare(strict_types=1);

return [
    'subscribed' => [
        'title' => 'Unsubscribe',
        'heading' => 'Unsubscribe from all news and offers from :app?',
        'body' => "You'll stop getting news and offers from :app.",
        'button' => 'Unsubscribe',
    ],

    'unsubscribed' => [
        'title' => 'Unsubscribed',
        'heading' => "You're unsubscribed",
        'body' => "You won't get any more news or offers from :app.",
        'again' => 'Changed your mind? You can subscribe again.',
        'button' => 'Subscribe again',
    ],

    'resubscribed' => [
        'title' => 'Subscribed',
        'heading' => "You're subscribed again",
        'body' => "You'll get news and offers from :app again.",
    ],

    'blocked' => [
        'title' => 'Not sending',
        'heading' => "We've stopped emailing this address",
        'body' => 'We no longer send emails from :app to this address.',
    ],

    'gone' => [
        'title' => 'Not on our lists',
        'heading' => "This address isn't on our lists",
        'body' => "You won't get news or offers from :app here.",
    ],

    'test' => 'This link came from a test email, so using it changes nothing.',

    'confirm' => [
        'title' => 'Confirm your subscription',
        'heading' => 'Confirm your subscription',
        'body' => 'Confirm that you want :list emails from :app.',
        'button' => 'Confirm',
    ],

    'confirmed' => [
        'title' => 'Subscribed',
        'heading' => "You're subscribed",
        'body' => 'Thanks for confirming. :list emails from :app will come to this address.',
    ],

    'invalid' => [
        'title' => 'Link not valid',
        'heading' => "This link doesn't work",
        'body' => 'It may be incomplete, or it was already used. If you copied it from an email, check that you copied all of it.',
    ],

    'authorize' => [
        'title' => 'Connect :client',
        'heading' => 'Connect :client to :app\'s email campaigns?',
        'full' => 'Signed in as :account, it will be able to read and change lists, subscribers, emails and campaigns, and start sending.',
        'read' => 'Signed in as :account, it will be able to read lists, subscribers, emails and campaigns, and change nothing.',
        'returns' => 'Approving sends you back to :host.',
        'document' => ':host describes this app.',
        'loopback' => 'This app runs on your own computer. Approve only if you started this connection yourself, just now.',
        'unnamed' => 'An unnamed app',
        'approve' => 'Approve',
        'deny' => 'Deny',
        'refused' => [
            'heading' => 'This connection can\'t continue',
        ],
        'no_rights' => [
            'heading' => 'This account can\'t use the email campaigns',
            'body' => ':account isn\'t allowed to use :app\'s email campaigns. Sign in with another account, or ask whoever runs :app.',
        ],
        'stale' => [
            'heading' => 'This page has expired',
            'body' => 'It was already used, or you signed out or in as someone else since it opened. Start connecting again from the app you were connecting.',
        ],
    ],

    'preview' => [
        'title' => 'Preview',
        'template' => 'Template',
        'campaign' => 'Campaign',
        'revision' => 'Revision :number',
        'frozen' => 'the copy sent, made from revision :number',
        'from' => 'From',
        'reply_to' => 'Reply-To',
        'subject' => 'Subject',
        'preheader' => 'Preheader',
        'none' => 'None',
        'not_configured' => 'No sender is configured',
        'languages' => 'Languages',
        'sample' => 'Filled in with made-up details: :name, :email. Its links open as a test email\'s do and change nothing.',
        'desktop' => 'Desktop (600 px)',
        'phone' => 'Phone (375 px)',
        'frame' => 'The email at :width px',
        'alone' => 'Open the email on its own page, at its full length',
        'text' => 'Plain text',
        'checks' => 'Pre-send checks',
        'checks_none' => 'Not run yet.',
        'checks_queued' => 'Queued, not finished yet.',
        'checks_failed' => 'The run failed: :message',
        'checks_done' => ':passed passed, :failed failed.',
        'check_items' => ':count item|:count items',
        'expired' => [
            'heading' => 'This preview has expired',
            'body' => 'A preview link lasts :days days. Ask for a new one.',
        ],
    ],
];
