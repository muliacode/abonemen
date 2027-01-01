<?php

namespace App\Enums;

/**
 * How asking a website for its icon ended. A fetch never throws: the page says which of these happened, in plain words.
 */
enum IconFetch: string
{
    /** The icon was fetched and is now the Subscription's logo. */
    case Saved = 'saved';

    /** The Connection is not on for the Household (or the Instance Admin withdrew it), so nothing was sent. */
    case NotAllowed = 'not-allowed';

    /** The Subscription has no web address that can be asked. */
    case NoAddress = 'no-address';

    /** The site could not be reached, or it gave no icon that can be used. */
    case NoIcon = 'no-icon';
}
