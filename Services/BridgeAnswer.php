<?php

namespace Modules\InterlineBridge\Services;

/**
 * One answer of the Interline Bridge, read by BridgeApi.
 *
 * kind says what to do next - the caller never looks at raw status codes:
 *   ok       2xx - done;
 *   off      nothing was sent: the switch is off, there is no key, this is a copy of the site, the Bridge has not
 *            confirmed the key yet, or the arguments of the request are not valid;
 *   net      no answer: no connection, timeout, an answer that is too long - try again later;
 *   server   5xx or 429 - the Bridge is unwell or asks to slow down - try again later;
 *   auth     401 / 403 - the key is wrong or revoked - stop, an administrator has to look;
 *   gone     404 - the Bridge knows no such shipment;
 *   held     409 - "someone else holds it";
 *   refused  any other 4xx - the Bridge will not take this request as it is; repeating it will not help.
 *            Also an answer that carries the status of a yes and says no in its body ("ok": false, or an
 *            "error" without "ok": true): a no is a no, whatever status it travels under.
 */
class BridgeAnswer
{
    public const OK = 'ok';

    public const OFF = 'off';

    public const NET = 'net';

    public const SERVER = 'server';

    public const AUTH = 'auth';

    public const GONE = 'gone';

    public const HELD = 'held';

    public const REFUSED = 'refused';

    public function __construct(
        public readonly string $kind,
        public readonly int $status = 0,
        public readonly ?array $data = null,
        public readonly string $error = '',
        public readonly int $ms = 0
    ) {
    }

    public function ok(): bool
    {
        return $this->kind === self::OK;
    }

    /** Worth another try later: the request itself was fine. */
    public function retry(): bool
    {
        return $this->kind === self::NET || $this->kind === self::SERVER;
    }

    public static function off(string $why): self
    {
        return new self(self::OFF, 0, null, $why);
    }

    public static function kindOf(int $status): string
    {
        return match (true) {
            $status >= 200 && $status < 300 => self::OK,
            $status === 401 || $status === 403 => self::AUTH,
            $status === 404 => self::GONE,
            $status === 409 => self::HELD,
            $status === 429 || $status >= 500 => self::SERVER,
            $status >= 400 => self::REFUSED,
            default => self::NET,   // 1xx, 3xx (redirects are not followed), anything odd
        };
    }
}
