<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Enums;

/**
 * Why a validation service gave no answer about an address, which decides
 * whether it may be asked again: each question may cost money.
 */
enum ValidationFailure: string
{
    /** It is busy and took no question: the same address may be asked about later. */
    case Later = 'later';

    /** It refuses the account (a wrong key, no plan): it would refuse every address alike until someone acts. */
    case Refused = 'refused';

    /** Anything else, a timeout among them: it may have answered, and charged, so the address is never asked about again. */
    case Unclear = 'unclear';
}
