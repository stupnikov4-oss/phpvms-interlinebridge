<?php

namespace Modules\InterlineBridge\Support;

/**
 * Static facts about the module: its name, version, addresses and files.
 *
 * Kept in a class, not in Laravel's config(): phpVMS rebuilds its configuration cache while a module is being
 * installed, before the module is loaded, so config('interlinebridge.*') can be missing on a site with cached
 * configuration. A class constant is always there.
 */
final class Meta
{
    /** The name of the module folder and of its row in the list of modules of phpVMS. */
    public const NAME = 'InterlineBridge';

    public const TITLE = 'Interline Bridge';

    public const VERSION = '1.0.4';

    /** Namespace of the views: view('interlinebridge::...'). */
    public const VIEWS = 'interlinebridge';

    /** Addresses: the pages of the pilots and of the administrator. */
    public const PILOT_PREFIX = 'interlinebridge';

    public const ADMIN_PREFIX = 'admin/interlinebridge';

    /** The freight table. */
    public const TABLE = 'ib_lots';

    public const PAYLOAD_PLANS = 'ib_payload_plans';

    /** Every table the module owns, in the order they are created (Lifecycle: is it all there, what to remove). */
    public const TABLES = [self::TABLE, self::PAYLOAD_PLANS];

    /**
     * The folder of the module inside storage/app - outside the web folder. In it:
     *   settings.json  the switches and the choices of the administrator. No secret in it;
     *   api.key        the API key of the Bridge, one line;
     *   key.json       which site the key was stored on (a copy of the site never talks to the Bridge);
     *   me.json        whose key it is, as the Bridge said;
     *   network.json   our gateways and airports, our give-back time, the names of the members - as read from the Bridge;
     *   waiting.json   the freight that waits at our gateways, as last read.
     */
    public const STORAGE_DIR = 'interlinebridge';

    /** One line a request to the Bridge: storage/logs/interlinebridge.log. */
    public const LOG_FILE = 'interlinebridge.log';

    /** What the lines of the module in the log of the site begin with. */
    public const LOG_MARK = 'Interline Bridge: ';

    /** Where the keeper of an airline edits its network and makes its key. */
    public const CONNECTION_URL = 'https://bridge.pac-va.com/app/connection';

    public const BRIDGE_URL = 'https://bridge.pac-va.com';

    public const LB_KG = 0.45359237;
}
