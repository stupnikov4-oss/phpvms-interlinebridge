<?php

namespace Modules\InterlineBridge\Support;

/**
 * WHERE THE BRIDGE LIVES AND HOW LONG IT IS WAITED FOR.
 *
 * One address, written here and nowhere else. There is no setting, no environment variable and no page that
 * changes it: the API key travels to this address only, so nothing an administrator (or somebody who got into
 * the admin panel) types can send the key anywhere else.
 */
final class Endpoint
{
    public const BASE = 'https://bridge.pac-va.com';

    /** The API a member's key opens. */
    public const PREFIX = '/api/v1';

    /** The open pages of the Bridge (no key): the list of members, the page of one member. */
    public const OPEN = '/api/public';

    /** Seconds: to connect, and to wait for an answer of the API. */
    public const CONNECT = 3;

    public const TIMEOUT = 8;

    /** Seconds to wait for an open page. */
    public const OPEN_TIMEOUT = 6;

    /** An answer of the API is never read past this size; an open page - past the second one. */
    public const MAX_BODY = 2097152;

    public const OPEN_MAX_BODY = 1048576;

    public static function userAgent(): string
    {
        return 'InterlineBridge-phpVMS/'.Meta::VERSION;
    }
}
