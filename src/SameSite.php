<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web;

/**
 * When a browser sends the cookies with requests that come from other sites.
 *
 * @api
 */
enum SameSite: string
{
    /** With links to the site; the usual choice. */
    case Lax = 'Lax';

    /** Never: a visitor who follows a link from elsewhere looks new on the first page. */
    case Strict = 'Strict';

    /** Always: for a page embedded in another site. Requires Secure. */
    case None = 'None';
}
