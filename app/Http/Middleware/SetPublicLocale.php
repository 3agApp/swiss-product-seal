<?php

namespace App\Http\Middleware;

use App\Enums\Locale;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Read the language a reader picked on the public pages.
 *
 * Kept in a plain cookie, so the messages the server sends back -- a
 * security check that failed, a serial nobody issued -- come back in the
 * language the rest of the page is in. A reader who never picked one is
 * answered in the first language their browser asks for that the page
 * speaks.
 */
class SetPublicLocale
{
    /**
     * The cookie the choice is kept in.
     */
    public const string COOKIE = 'public_lang';

    /**
     * The header the page's switch sends the language it just picked in.
     */
    public const string HEADER = 'X-Public-Locale';

    /**
     * Handle an incoming request.
     *
     * The switch writes the cookie in the browser as well, but a browser
     * will not let a page's script replace a cookie the server once marked
     * HttpOnly. The choice it sends along is therefore written back from
     * here, which replaces whatever the browser held.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $switchedTo = Locale::tryFrom((string) $request->header(self::HEADER));

        if ($switchedTo !== null) {
            self::remember($switchedTo);
        }

        $chosen = $request->cookie(self::COOKIE);

        $locale = $switchedTo
            ?? (is_string($chosen) ? Locale::tryFrom($chosen) : null)
            ?? Locale::tryFrom((string) $request->getPreferredLanguage(Locale::values()))
            ?? Locale::default();

        App::setLocale($locale->value);

        return $next($request);
    }

    /**
     * Keep a language on this browser for a year, readable by the public
     * page's script so its switch can change it again.
     */
    public static function remember(Locale $locale): void
    {
        Cookie::queue(Cookie::make(self::COOKIE, $locale->value, 60 * 24 * 365, httpOnly: false));
    }
}
