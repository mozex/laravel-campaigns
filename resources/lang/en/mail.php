<?php

declare(strict_types=1);

return [
    'confirm' => [
        'subject' => 'Confirm your subscription to :list',
        'heading' => 'Confirm your subscription',
        'body' => 'Someone, hopefully you, asked for :list emails from :app at this address. Confirm, and they will start coming.',
        'button' => 'Confirm my subscription',
        'link' => "If the button doesn't work, open this link:",
        'ignore' => "Didn't ask for this? Ignore this email and you won't be added.",
    ],

    'alert' => [
        'paused_subject' => ':app: the campaign ":campaign" paused itself',
        'paused' => 'The campaign ":campaign" (:key) is paused, and nothing more goes out until it is resumed. Why:',
        'paused_next' => 'Read its report and find the cause before resuming it.',
        'held_subject' => ':app: the campaign ":campaign" held a group of addresses',
        'held' => 'The campaign ":campaign" (:key) holds back its :count unsent emails to the group :group, which bounces well above its estimate. It keeps sending to everyone else. Why:',
        'held_next' => 'Its status lists the groups it holds (held_groups). Find out why the group bounces before releasing it (release_held).',
        'complaint_subject' => ':app: the campaign ":campaign" got its first spam report',
        'complaint' => 'Someone marked an email of the campaign ":campaign" (:key) as spam. It keeps sending: it pauses itself at :count spam reports before :until emails, and above :rate% after that.',
        'stalled_subject' => ':app: campaign emails are waiting on the queue',
        'stalled' => ':count emails of the campaign ":campaign" (:key) have waited on the ":queue" queue since :since, and it sends nothing more until they move.',
        'stalled_next' => 'Check that a worker runs that queue. This notice comes at most once every :hours hours.',
        'queue_stalled_subject' => ':app: jobs are waiting on the campaigns queue',
        'queue_stalled' => 'The oldest job on the ":queue" queue (connection ":connection") has waited since :since. Double opt-in emails, the sending service\'s feedback, campaign starts and their emails all wait behind it.',
        'undeliverable_subject' => ':app: an address check found :count people no mail can reach',
        'undeliverable' => 'An address check found :count more people no mail can reach, among the :among who aren\'t opted out, blocked or sunset. Why:',
        'undeliverable_reason' => ':count: :reason',
        'undeliverable_reasons' => [
            'malformed' => 'not an address mail can go to',
            'ip_domain' => 'an IP address in place of a domain',
            'gmail_name' => 'a name Gmail gives nobody',
            'reserved' => 'a domain kept for tests and examples',
            'no_records' => 'their domain has no mail server and no address',
            'nxdomain' => 'their domain doesn\'t exist',
            'null_mx' => 'their domain says it takes no mail',
            'mx_nowhere' => 'their domain\'s mail servers lead nowhere',
            'mx_loopback' => 'their domain\'s mail servers point back at the sender',
        ],
        'undeliverable_left_out' => 'Campaigns leave them out from now on.',
        'undeliverable_mailed' => 'Campaigns still mail them, since addresses.leave_out_undeliverable is off.',
        'undeliverable_next' => 'After a first check of an old list this is usual. Otherwise the server\'s resolver may be answering wrongly: run php artisan campaigns:check --network on the server that checked, and set addresses.leave_out_undeliverable to false (update_settings) until you know. A domain that takes mail is cleared at its next check.',
        'settings_subject' => ':app: campaign settings changed',
        'settings' => ':by changed these campaign settings:',
        'settings_someone' => 'Someone',
        'settings_change' => ':setting, from :from to :to',
        'settings_rules' => 'The house rules every agent session follows now read:',
        'settings_no_rules' => '(none: they were cleared)',
        'settings_next' => 'Every change to these settings or the house rules is mailed to the alert address, and a changed alert address to the one it replaced. If nobody you know made it, put the old values back (get_settings shows each one\'s history) and revoke the token or connection that made it (php artisan campaigns:token, campaigns:connections).',
    ],

    'footer' => [
        'sent_to' => ':app sent this email to :email.',
        'unsubscribe' => 'Unsubscribe or change your email preferences',
        'privacy' => 'Privacy policy',
    ],
];
