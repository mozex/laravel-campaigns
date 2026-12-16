<?php

declare(strict_types=1);

return [
    // What Rules\Deliverable tells the person filling in a form.
    'deliverable' => [
        'invalid' => 'No mailbox can have this email address. Check it for a typing mistake.',
        'gmail_name' => "This isn't a Gmail address: Gmail names have 6 to 30 letters, numbers and dots. Check it for a typing mistake.",
        'reserved' => "Email can't reach this address. Use one you can read.",
        'throwaway' => "Temporary email addresses aren't accepted here. Use one you'll keep.",
        'typo' => "Email can't reach this address. Did you mean :suggestion?",
    ],
];
