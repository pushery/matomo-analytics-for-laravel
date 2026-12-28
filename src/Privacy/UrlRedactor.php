<?php

declare(strict_types=1);

namespace MatomoAnalytics\Privacy;

use Illuminate\Support\Facades\Config as ConfigFacade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;
use MatomoAnalytics\Support\Config;
use Throwable;

/**
 * Strips secrets and PII out of URLs before they are sent to Matomo. Sensitive
 * query parameters (api tokens, passwords, signatures, …) keep their key but have
 * their value replaced, so do the secret of a route path and the user and password
 * in front of a host, and arbitrary regex patterns can scrub anything else. The
 * key segment is preserved so reports still show "a token was present" without
 * leaking its value into analytics, logs, or shared dashboards. Under a base domain
 * the host loses the labels that name a tenant, and keeps those of the application's own hosts.
 *
 * An address in a value, as in `?redirect=%2Freset-password%2F…`, or one whose first part is the
 * name of a parameter is read like the address around it, and a character counts in its encoded
 * spelling too. Every reader works on the address as it came, and what they find is replaced once
 * at the end, so no reader changes what another one looks for, and what is not replaced keeps its
 * spelling.
 *
 * A pattern that fails on a URL closes rather than opens: `preg_replace()` answers null and
 * `preg_match()` false without a warning when the subject makes it fail, with bytes that are no
 * UTF-8 under `/u` or past a backtracking limit, and the URL then goes out as the replacement
 * alone, because what the pattern had to hide is somewhere in it.
 */
final class UrlRedactor
{
    /**
     * What may stand between a listed name and its `=`: any number of bracket pairs, written out
     * (`[0]`) or percent-encoded (`%5B0%5D`). The snippet hands the same expression to the
     * browser, where JavaScript reads it with the same meaning.
     *
     * @internal
     */
    public const string ARRAY_FORMS = '(?:\[[^\]&#]*\]|%5B(?:(?!%5D)[^&#])*%5D)*';

    /**
     * The user and password in front of a host, `jane:secret` in `//jane:secret@a.test`: what
     * stands between the `//` that starts the address, behind a scheme or without one, and the
     * last `@` in front of its path, query or fragment. Spaces and control characters in front of
     * the address do not count, because a browser drops them. The snippet hands the same
     * expression to the browser.
     *
     * @internal
     */
    public const string USERINFO = '^([\x00-\x20]*(?:[a-zA-Z][a-zA-Z0-9+.-]*:)?//)[^/?#]+(?=@)';

    /**
     * How many addresses are read inside one another below an address. A redirect target that
     * carries a redirect target of its own makes two, so three leave one to spare. A level reads
     * its text once for each pattern and once more from every match on. A name or a value below
     * that which still holds an encoded address is replaced as a whole, so nothing goes out
     * unread. The snippet hands the number to the browser.
     *
     * @internal
     */
    public const int DEPTH = 3;

    /** A percent-encoded character RFC 3986 §2.3 calls unreserved: decoding it names the same address. */
    private const string UNRESERVED_ESCAPE = '/%(?:2[de]|3[0-9]|4[1-9a-f]|5[0-9af]|6[1-9a-f]|7[0-9ae])/i';

    /** A percent-encoded ASCII character. Every other escape stays as it is, a broken one as well. */
    private const string ASCII_ESCAPE = '/%[0-7][0-9a-f]/i';

    /** What tells an address still encoded: an encoded `/`, `?` or `#`, or an escape encoded again. */
    private const string ENCODED_ADDRESS = '/%(?:2f|3f|23|25[0-9a-f]{2})/i';

    /**
     * The parts of a route condition that can stand for a slash: an escape, a character class,
     * `.` and `/` itself.
     */
    private const string SLASH_CANDIDATES = '~\\\\(?:[pPxo]\{[^}]*\}|[pPc].|x[0-9a-fA-F]{0,2}|[0-7]{1,3}|.)|\[\^?\]?(?:\[:\^?[a-z]+:\]|\\\\.|[^\]\\\\])*+\]|[./]~su';

    /**
     * How a name or a value starts that is read as an address even where nothing in it is encoded:
     * a path, or a scheme and `//`.
     */
    private const string ADDRESS_START = '~^(?:/|[a-z][a-z0-9+.-]*://)~i';

    /** The paths Laravel's starter kits give the route `password.reset`. */
    private const array RESET_PASSWORD_URIS = ['reset-password/{token}', 'password/reset/{token}'];

    /**
     * A domain name as `privacy.redact.base_domains` holds one, and an entry of
     * `privacy.redact.kept_labels`: labels of letters, digits and inner hyphens, joined by dots.
     *
     * Both readers trim an entry before they match it, so no line feed is left at its end for `$`
     * to stop before.
     */
    private const string DOMAIN_NAME = '/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*$/';

    /** One segment of a path, up to the next separator. */
    private const string SEGMENT = '[^/?#&]+';

    /** As many segments of a path as there are, up to the query or the fragment. */
    private const string SEGMENTS = '[^?#&]+';

    /** What a URL carries in front of its path: a scheme, `//` and the authority, or nothing in a bare path. */
    private const string ORIGIN = '(?:(?:[a-zA-Z][a-zA-Z0-9+.-]*:)?//[^/?#]*)?';

    public function redact(string $url): string
    {
        if (! Config::bool('matomo-analytics.privacy.redact.enabled', true)) {
            return $url;
        }

        $replacement = Config::string('matomo-analytics.privacy.redact.replacement', 'REDACTED');
        $patterns = [
            ...array_map(static fn (string $pattern): string => '~'.$pattern.'~i', $this->hostPatterns()),
            '~'.self::USERINFO.'~',
            ...array_map(static fn (string $pattern): string => '~'.$pattern.'~', $this->pathPatterns()),
        ];
        $secrets = $this->secrets($url, $patterns, $this->parameterPattern(), 0);
        $url = $secrets === null ? $replacement : $this->replaceRanges($url, $secrets, $replacement);

        return $this->redactPatterns($url, $replacement);
    }

    /**
     * Patterns for the host of a URL under one of the domains in `privacy.redact.base_domains`,
     * where a tenant's name stands in a subdomain. Each captures what comes before the host, the
     * scheme and any credentials, and the base domain itself, and matches every label between
     * them: `northwind.example.test` becomes `REDACTED.example.test`, and the base domain on its
     * own stays. In a syntax PHP and JavaScript read alike, without regard to case, so the
     * browser applies the same list.
     *
     * A host of the application itself stays as well: where `privacy.redact.kept_labels` names
     * `app`, a lookahead refuses the match for `app.example.test`, and only for a host whose labels
     * in front of the domain are exactly that entry. It adds no group, so the two the browser reads
     * are still the prefix and the domain.
     *
     * @return list<string>
     */
    public function hostPatterns(): array
    {
        $domains = $this->baseDomains();

        if ($domains === []) {
            return [];
        }

        $kept = array_map(static fn (string $label): string => str_replace('.', '\.', $label), $this->keptLabels());
        $patterns = [];

        foreach ($domains as $domain) {
            $escaped = str_replace('.', '\.', $domain);
            $stays = $kept === [] ? '' : '(?!(?:'.implode('|', $kept).')\.'.$escaped.'(?:[:/?#]|$))';

            $patterns[] = '^((?:[a-z][a-z0-9+.-]*:)?//(?:[^/?#@]*@)?)'.$stays.'[^/?#@:]+(\.'.$escaped.')(?=[:/?#]|$)';
        }

        return $patterns;
    }

    /**
     * Patterns for a secret that stands in a path, where no parameter name reaches it: the token
     * of a password-reset link or of a magic link. Each captures everything in front of the secret
     * and matches the secret behind it, in a syntax PHP and JavaScript read alike, so the browser
     * applies the same list. Both read every pattern against the address with its unreserved
     * characters decoded, overlapping matches included, and replace what they found once at the
     * end. The text of a route matches in its encoded spelling as well.
     *
     * Every registered route whose URI names one of the parameters in `privacy.redact.path_params`
     * gives a pattern for each of them, `token` by default, so a magic-link route such as
     * `magic-link/verify/{token}` is covered without a pattern of its own. A parameter counts by its
     * name or by the field of its binding, `{invitation:token}`. The reset link is built in beside
     * them: the path the application registers for `password.reset` and the two the starter kits
     * use, whatever the list says.
     *
     * @return list<string>
     */
    public function pathPatterns(): array
    {
        try {
            $route = Route::getRoutes()->getByName('password.reset');
        } catch (Throwable) {
            $route = null;
        }

        $base = $this->basePath();
        $candidates = $route === null
            ? []
            : $this->tokenPatterns($route->uri(), ['token'], $base, $route->bindingFields(), $route->wheres);

        foreach (self::RESET_PASSWORD_URIS as $uri) {
            foreach ($this->tokenPatterns($uri, ['token'], $base) as $pattern) {
                $candidates[] = $pattern;
            }
        }

        $params = array_values(array_filter(
            Config::stringList('matomo-analytics.privacy.redact.path_params'),
            static fn (string $param): bool => $param !== '',
        ));

        if ($params !== []) {
            try {
                $routes = Route::getRoutes()->getRoutes();
            } catch (Throwable) {
                $routes = [];
            }

            foreach ($routes as $registered) {
                foreach ($this->tokenPatterns($registered->uri(), $params, $base, $registered->bindingFields(), $registered->wheres) as $pattern) {
                    $candidates[] = $pattern;
                }
            }
        }

        $patterns = [];

        foreach ($candidates as $pattern) {
            if (! in_array($pattern, $patterns, true)) {
                $patterns[] = $pattern;
            }
        }

        return $patterns;
    }

    /**
     * The payload with every field `privacy.redact.keys` names redacted. A field counts by its
     * name as Matomo reads it, so a custom parameter spelled `download[]`, `c.t` or ` link` is
     * `download`, `c_t` or `link`, and keeps its spelling.
     *
     * A payload is redacted when it is built. One that waited, in the dead-letter table for days,
     * carries the redaction of the day it was built, and passing it through here again applies
     * today's. A value that is already redacted comes back unchanged.
     *
     * @param  array<string, scalar>  $payload
     * @return array<string, scalar>
     */
    public function redactPayload(array $payload): array
    {
        $keys = $this->keys();

        foreach ($payload as $name => $value) {
            if (is_string($value) && in_array($this->readName((string) $name), $keys, true)) {
                $payload[$name] = $this->redact($value);
            }
        }

        return $payload;
    }

    /**
     * The payload fields to redact: those `privacy.redact.keys` names, each as Matomo reads it,
     * and `_ref` wherever `urlref` is one of them.
     *
     * matomo.js sends the referrer twice. `urlref` is the referrer of the page, and `_ref` the
     * one it keeps in its `_pk_ref` cookie for conversion attribution and adds to every request
     * while the cookie lives. A list that names the referrer means both, so a published config
     * written before `_ref` was known covers it too. The server and the browser read this list.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        $keys = array_values(array_filter(
            array_map($this->readName(...), Config::stringList('matomo-analytics.privacy.redact.keys')),
            static fn (string $key): bool => $key !== '',
        ));

        if (in_array('urlref', $keys, true) && ! in_array('_ref', $keys, true)) {
            $keys[] = '_ref';
        }

        return $keys;
    }

    /**
     * A parameter name as PHP reads it from a request, and so as Matomo does: spaces in front are
     * dropped, a dot or a space becomes `_`, and brackets name a key inside the value.
     */
    private function readName(string $name): string
    {
        parse_str(rawurlencode($name).'=1', $read);

        return (string) array_key_first($read);
    }

    /**
     * The names in `privacy.redact.query_params` as one pattern, or null without any.
     *
     * One pass over an address, not one per parameter. Close to thirty names ship by default, and
     * a separate scan per name would read each URL a payload carries once for every name. The
     * names go into one alternation instead. Each match is independent of the others, so the
     * combined pattern finds exactly what the sequence of patterns found: `[?&#]` anchors every
     * branch to a parameter boundary, and `[^&#]*` stops at the next one.
     *
     * The parameters start at the first `?` or `#`, and the fragment is read like the query:
     * OAuth, OpenID Connect and magic-link flows carry their token there
     * (`#access_token=…&token_type=bearer`), and the beacons send the page's whole address.
     * Scheme, host and path are not read, so an `&` in a path is never read as a parameter.
     */
    private function parameterPattern(): ?string
    {
        $names = [];

        foreach (Config::stringList('matomo-analytics.privacy.redact.query_params') as $param) {
            if ($param !== '') {
                $names[] = preg_quote($param, '/');
            }
        }

        // Match `name=` and the array forms `name[]=`, `name[0]=` and `name[a][b]=`, so a
        // bracketed key does not let the value slip through unredacted. Each bracket may also be
        // percent-encoded: `fullUrl()` rebuilds the query with `http_build_query()`, which writes
        // `name%5B0%5D=`, and a link generated the same way keeps that spelling. The `i` flag
        // covers a lowercase `%5b` as it covers the name.
        return $names === [] ? null : '/([?&#](?:'.implode('|', $names).')'.self::ARRAY_FORMS.'=)[^&#]*/i';
    }

    /**
     * The secrets of an address and of the addresses inside its parameters, as ranges over it:
     * where each starts and ends, in bytes, and inside how many addresses it stands. Null where
     * PCRE fails.
     *
     * The patterns and the names read the address with its unreserved characters decoded, which
     * RFC 3986 §2.3 makes the same address. What values() names in its parameters is then read with
     * every ASCII character decoded, as an address of its own, down to DEPTH addresses inside one
     * another. Every level reads its text once for each pattern, and once more from behind the
     * start of every match, so that matches which overlap are found.
     *
     * @param  list<string>  $patterns
     * @return list<array{int, int, int}>|null
     */
    private function secrets(string $address, array $patterns, ?string $parameters, int $depth): ?array
    {
        $read = $this->decoded($address, self::UNRESERVED_ESCAPE);
        $found = $read === null ? null : $this->secretsAsRead($read[0], $patterns, $parameters);
        $values = $this->values($address, $depth);

        if ($read === null || $found === null || $values === null) {
            return null;
        }

        $secrets = [];

        foreach ($found as [$start, $end]) {
            $secrets[] = [$this->originalPosition($start, $read[1]), $this->originalPosition($end, $read[1]), $depth];
        }

        // A part the readers above replace as a whole is read as well. What that finds lies inside
        // the range and changes nothing.
        foreach ($values as [$start, $end]) {
            $value = substr($address, $start, $end - $start);

            if ($depth === self::DEPTH) {
                if (preg_match(self::ENCODED_ADDRESS, $value) !== 0) {
                    $secrets[] = [$start, $end, $depth];
                }

                continue;
            }

            $inside = $this->decoded($value, self::ASCII_ESCAPE);

            // It is an address of its own where it decodes to another text or starts like one.
            // What stands in front of a query, at 0, has been read as it stands already.
            if ($inside !== null && $inside[0] === $value && ($start === 0 || preg_match(self::ADDRESS_START, $value) === 0)) {
                continue;
            }

            $deeper = $inside === null ? null : $this->secrets($inside[0], $patterns, $parameters, $depth + 1);

            if ($inside === null || $deeper === null) {
                return null;
            }

            foreach ($deeper as [$from, $to, $level]) {
                $secrets[] = [$start + $this->originalPosition($from, $inside[1]), $start + $this->originalPosition($to, $inside[1]), $level];
            }
        }

        return $secrets;
    }

    /**
     * Where the secrets that the patterns and the parameter names find in one reading of an address
     * start and end. Null where PCRE fails on it.
     *
     * @param  list<string>  $patterns
     * @return list<array{int, int}>|null
     */
    private function secretsAsRead(string $read, array $patterns, ?string $parameters): ?array
    {
        $secrets = [];

        foreach ($patterns as $pattern) {
            $found = $this->secretsOf($pattern, $read);

            if ($found === null) {
                return null;
            }

            foreach ($found as $secret) {
                $secrets[] = $secret;
            }
        }

        if ($parameters === null) {
            return $secrets;
        }

        $count = preg_match_all($parameters, $read, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE, strcspn($read, '?#'));

        foreach ($matches as $match) {
            $secrets[] = [$match[0][1] + strlen($match[1][0]), $match[0][1] + strlen($match[0][0])];
        }

        return $count === false ? null : $secrets;
    }

    /**
     * Where each secret a pattern finds in an address starts and ends, in bytes: behind the first
     * group, and in front of the second where the pattern has one, as a host pattern keeps its
     * domain. The search goes on one byte behind the start of a match rather than behind its end,
     * so that matches which overlap are all found. Null where PCRE fails on the address.
     *
     * @return list<array{int, int}>|null
     */
    private function secretsOf(string $pattern, string $address): ?array
    {
        $secrets = [];
        $offset = 0;

        while (($found = preg_match($pattern, $address, $match, PREG_OFFSET_CAPTURE, $offset)) === 1) {
            [$matched, $start] = $match[0];
            $secrets[] = [$start + strlen($match[1][0]), $start + strlen($matched) - strlen($match[2][0] ?? '')];
            $offset = $start + 1;
        }

        return $found === false ? null : $secrets;
    }

    /**
     * Where the parts of an address that are read as addresses of their own start and end: for each
     * parameter behind a `?`, `&` or `#` from the first `?` or `#` on, the value, which is the whole
     * parameter where it has no `=`. Inside a value, what stands in front of the query counts as one
     * more, because an address in a value may be encoded twice. Null where PCRE fails.
     *
     * Where the name holds an address, it is read alone, and name, `=` and value are read together
     * as one text as well. Laravel splits a query at its first `=`, also where the query is nothing
     * but an address with a query of its own, so `?/foo?token=abc` arrives as the name
     * `%2Ffoo%3Ftoken` and the value `abc`, and neither of the two holds a secret alone. The name
     * alone counts too, because a pattern that asks where a path or a host ends does not match it
     * with `=` and the value behind. The value is read on its own as well, whatever the name holds:
     * a host, a user and password in front of it and a route of parameters alone match only at the
     * start of an address. What the readings find is joined, and each character of a parameter is
     * in two of them at most.
     *
     * @return list<array{int, int}>|null
     */
    private function values(string $address, int $depth): ?array
    {
        $query = strcspn($address, '?#');
        $values = $depth > 0 ? [[0, $query]] : [];
        $count = preg_match_all('~[?&#](?:([^?&#=]*)=)?([^?&#]*)~', $address, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE, $query);

        foreach ($matches as [, [$name, $at], [$value, $start]]) {
            $named = $name !== '' && $this->holdsAddress($name);

            if ($named) {
                $values[] = [$at, $at + strlen($name)];
            }

            if ($value === '') {
                continue;
            }

            if ($named) {
                $values[] = [$at, $start + strlen($value)];
            }

            $values[] = [$start, $start + strlen($value)];
        }

        return $count === false ? null : $values;
    }

    /**
     * Whether a text may be an address of its own: it reads otherwise with its ASCII characters
     * decoded, or it starts like one. The answer is yes where PCRE fails to decode it, because in
     * doubt more is read.
     */
    private function holdsAddress(string $text): bool
    {
        $inside = $this->decoded($text, self::ASCII_ESCAPE);

        return $inside === null || $inside[0] !== $text || preg_match(self::ADDRESS_START, $text) !== 0;
    }

    /**
     * A text with the escapes a pattern names decoded, and where in the result each decoded
     * character stands, in order. Null where PCRE fails on the text.
     *
     * @return array{string, list<int>}|null
     */
    private function decoded(string $text, string $escape): ?array
    {
        $count = preg_match_all($escape, $text, $matches, PREG_OFFSET_CAPTURE);
        $result = '';
        $places = [];
        $done = 0;

        foreach ($matches[0] as [$code, $at]) {
            $result .= substr($text, $done, $at - $done);
            $places[] = strlen($result);
            $result .= rawurldecode($code);
            $done = $at + 3;
        }

        return $count === false ? null : [$result.substr($text, $done), $places];
    }

    /**
     * Where a position of a decoded text stood in the text it was read from: every character
     * decoded in front of it took two more there.
     *
     * @param  list<int>  $places  where the decoded characters stand, in order
     */
    private function originalPosition(int $position, array $places): int
    {
        $low = 0;
        $high = count($places);

        while ($low < $high) {
            $middle = intdiv($low + $high, 2);

            if ($places[$middle] < $position) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $position + 2 * $low;
    }

    /**
     * The URL with each range replaced, ranges that overlap or touch joined into one first, which
     * counts as standing in the outermost of their addresses. The replacement is encoded once for
     * the URL and once more for every address the range is inside, so that it reads the same there
     * the next time.
     *
     * @param  list<array{int, int, int}>  $ranges
     */
    private function replaceRanges(string $url, array $ranges, string $replacement): string
    {
        sort($ranges);
        $joined = [];

        foreach ($ranges as [$start, $end, $depth]) {
            $last = array_key_last($joined);

            if ($last !== null && $start <= $joined[$last][1]) {
                $joined[$last][1] = max($joined[$last][1], $end);
                $joined[$last][2] = min($joined[$last][2], $depth);
            } else {
                $joined[] = [$start, $end, $depth];
            }
        }

        $result = '';
        $done = 0;

        foreach ($joined as [$start, $end, $depth]) {
            $encoded = rawurlencode($replacement);

            for ($level = 0; $level < $depth; $level++) {
                $encoded = rawurlencode($encoded);
            }

            $result .= substr($url, $done, $start - $done).$encoded;
            $done = $end;
        }

        return $result.substr($url, $done);
    }

    /**
     * One pattern for each segment of a route URI that carries one of the parameters given:
     * `(/reset-password/)[^/?#&]+` for `reset-password/{token}`, the path in front of the secret and
     * then the secret, wherever the path occurs in a URL. Another parameter in front of it matches
     * any one segment.
     *
     * A parameter that shares its segment with text keeps the text in front of it, and the secret
     * runs from the parameter to the end of the segment. One whose condition lets it hold a slash
     * runs up to the next `?`, `#` or `&`.
     *
     * Behind a parameter in front of the secret whose condition lets it hold a slash, where the
     * secret starts cannot be told, so everything is replaced from the first place it can stand, up
     * to the next `?`, `#` or `&`. A lookahead asks whether the route matches the address, as
     * greedily as the router reads it, and the group in front of the secret then takes each such
     * parameter as short as it can: `(?=/docs/[^?#&]+/[^/?#&]+(?=/edit…))(/docs/[^?#&]+?/)[^?#&]+`
     * for `docs/{path}/{token}/edit`, which makes `/docs/a/b/c/edit` into `/docs/a/REDACTED`.
     *
     * A secret with only parameters in front of its segment has no text to place it, so its pattern
     * starts where the paths of the application start, behind the host and the path the application
     * is served under, and asks for the rest of the route behind the secret.
     * `{workspace}/instances/{instance}` redacts `northwind` in `/northwind/instances/42` and leaves
     * the host, the other segments and a path such as `/login` alone. A route of parameters alone,
     * such as `{team}/{token}`, asks for a path that ends where the route does.
     *
     * @param  list<string>  $params
     * @param  array<array-key, mixed>  $fields  the binding fields of the route, by parameter
     * @param  array<array-key, mixed>  $wheres  the conditions of the route, by parameter
     * @return list<string>
     */
    private function tokenPatterns(string $uri, array $params, string $base, array $fields = [], array $wheres = []): array
    {
        $segments = explode('/', trim($uri, '/'));
        $patterns = [];

        foreach ($segments as $index => $segment) {
            $pieces = $this->pieces($segment);
            $first = array_find_key($pieces, fn (string $piece): bool => $this->isSecret($piece, $params, $fields));

            if ($first === null) {
                continue;
            }

            $before = array_slice($segments, 0, $index);
            $behind = array_slice($segments, $index + 1);
            $front = array_slice($pieces, 0, $first);
            $value = array_slice($pieces, $first);
            $anchored = ! $this->holdsText($before);
            // Whether a parameter in front of the secret may run over several segments.
            $spread = array_any(
                [...$before, implode('', $front)],
                fn (string $earlier): bool => array_any($this->pieces($earlier), fn (string $piece): bool => $this->holdsSlash($piece, $wheres)),
            );
            $head = ($anchored ? self::ORIGIN.$base : '').'/'.implode('', array_map(
                fn (string $earlier): string => $this->segmentPattern($earlier, $wheres).'/',
                $before,
            )).$this->piecesPattern($front, true, $wheres);

            if (array_any($value, fn (string $piece): bool => $this->holdsSlash($piece, $wheres))) {
                // The value runs on over the slashes, so what the route has behind it may be anywhere
                // further along the path.
                $rest = $anchored || $spread ? $this->piecesPattern(array_slice($value, 1)).$this->shapeOf($behind, $wheres) : '';
                $tail = ($rest === '' ? '' : '(?=[^?#&]*?'.$rest.'(?![^/?#&]))').self::SEGMENTS;
            } else {
                $tail = $this->piecesPattern($value);

                // Text behind the parameter has to end the segment, as it does in the route.
                if (! str_ends_with($segment, '}')) {
                    $tail .= '(?![^/?#&])';
                }

                if ($anchored || $spread) {
                    // A route without any text would match every longer path as well, so a path has to
                    // end where such a route does. Any other route is placed by its text.
                    $end = $this->holdsText($segments) ? '(?:[/?#&]|$)' : '/*(?:[?#&]|$)';
                    $tail .= '(?='.$this->shapeOf($behind, $wheres).$end.')';
                }
            }

            // Behind segments that run over slashes, any of them may be the secret. The greedy
            // pattern only asks whether the route matches, and what goes starts behind the head with
            // those parameters as short as they can be.
            $patterns[] = ($anchored ? '^' : '').($spread
                ? '(?='.$head.$tail.')('.str_replace(self::SEGMENTS, self::SEGMENTS.'?', $head).')'.self::SEGMENTS
                : '('.$head.')'.$tail);
        }

        return $patterns;
    }

    /**
     * A segment of a route URI in its pieces, text and parameters: `post-{id}` is `post-` and `{id}`.
     *
     * @return list<string>
     */
    private function pieces(string $segment): array
    {
        $pieces = preg_split('/(\{[^{}]*\})/', $segment, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

        return $pieces === false ? [] : $pieces;
    }

    /** The name of the parameter a piece of a segment stands for, or null for a piece of text. */
    private function parameterName(string $piece): ?string
    {
        return preg_match('/^\{([^}?]+)\??\}$/D', $piece, $name) === 1 ? $name[1] : null;
    }

    /**
     * Whether a piece is a parameter whose name, or the field of whose binding, is one of the names.
     *
     * @param  list<string>  $params
     * @param  array<array-key, mixed>  $fields
     */
    private function isSecret(string $piece, array $params, array $fields): bool
    {
        $name = $this->parameterName($piece);

        return $name !== null && (in_array($name, $params, true) || in_array($fields[$name] ?? null, $params, true));
    }

    /** @param list<string> $segments */
    private function holdsText(array $segments): bool
    {
        return array_any($segments, fn (string $segment): bool => array_any(
            $this->pieces($segment),
            fn (string $piece): bool => $this->parameterName($piece) === null,
        ));
    }

    /**
     * Whether a piece is a parameter whose condition lets it hold a slash, and so run over several
     * segments. It does as soon as one part of the condition can stand for a slash, whatever the
     * rest asks for: `[0-9]{4}/[0-9]{2}` as well as `.*\.pdf`. In doubt the answer is yes, because
     * that redacts more rather than less, so a lookahead such as `(?!admin/)[a-z]+` counts too.
     * The condition is read with the flags Symfony compiles it with, `sDu`. One that PCRE cannot
     * compile that way counts as one that does not: Laravel cannot match such a route either.
     *
     * @param  array<array-key, mixed>  $wheres
     */
    private function holdsSlash(string $piece, array $wheres): bool
    {
        $name = $this->parameterName($piece);
        $condition = $name === null ? null : ($wheres[$name] ?? null);

        if (! is_string($condition)) {
            return false;
        }

        // The delimiters and flags Symfony compiles the condition of a route between.
        if ($this->compileError('{^(?:'.$condition.')$}sDu') !== null) {
            return false;
        }

        preg_match_all(self::SLASH_CANDIDATES, $condition, $candidates);

        return array_any($candidates[0], function (string $candidate): bool {
            // A backreference or another escape that says nothing on its own does not compile.
            $pattern = '{^(?:'.$candidate.')$}sDu';

            return $this->compileError($pattern) === null && preg_match($pattern, '/') === 1;
        });
    }

    /**
     * The segments of a route behind the secret, as the pattern a path has to continue with: each as
     * segmentPattern() reads it, an optional one as a segment that may be missing.
     *
     * @param  list<string>  $segments
     * @param  array<array-key, mixed>  $wheres
     */
    private function shapeOf(array $segments, array $wheres): string
    {
        $shape = '';

        foreach ($segments as $segment) {
            $shape .= preg_match('/^\{[^}]*\?\}$/D', $segment) === 1
                ? '(?:/'.$this->segmentPattern($segment, $wheres).')?'
                : '/'.$this->segmentPattern($segment, $wheres);
        }

        return $shape;
    }

    /**
     * A segment of a route URI as the pattern of a path: a segment that is one parameter as any one
     * segment, or as several where its condition allows a slash, and every other segment piece by
     * piece.
     *
     * @param  array<array-key, mixed>  $wheres
     */
    private function segmentPattern(string $segment, array $wheres): string
    {
        $pieces = $this->pieces($segment);

        if (count($pieces) !== 1 || $this->parameterName($pieces[0]) === null) {
            return $this->piecesPattern($pieces, false, $wheres);
        }

        return $this->holdsSlash($pieces[0], $wheres) ? self::SEGMENTS : self::SEGMENT;
    }

    /**
     * Pieces of one segment as a pattern: text as written, and a parameter as the shortest piece in
     * front of what follows it, or as the rest of the segment where it ends one. A parameter whose
     * condition, where one is given, lets it hold a slash takes as many segments as there are.
     *
     * @param  list<string>  $pieces
     * @param  array<array-key, mixed>  $wheres
     */
    private function piecesPattern(array $pieces, bool $followed = false, array $wheres = []): string
    {
        $pattern = '';

        foreach ($pieces as $index => $piece) {
            $pattern .= match (true) {
                $this->parameterName($piece) === null => $this->escaped($piece),
                $this->holdsSlash($piece, $wheres) => self::SEGMENTS,
                default => self::SEGMENT.($followed || $index < count($pieces) - 1 ? '?' : ''),
            };
        }

        return $pattern;
    }

    /**
     * Literal text of a route as a pattern of a path. A letter, a digit and `-._~` stand for
     * themselves, because a path is read with those decoded. Every other character stands for itself
     * or for its bytes percent-encoded, with the hex digits in either case: `ü` or `%C3%BC`. Spelled
     * out without the `i` flag, because PHP and JavaScript share the patterns.
     */
    private function escaped(string $literal): string
    {
        return (string) preg_replace_callback(
            // A character of several bytes as a whole, or any byte but a letter, a digit, `_` and `-`.
            '/[\xC2-\xF4][\x80-\xBF]+|[^A-Za-z0-9_-]/',
            static function (array $match): string {
                $quoted = (string) preg_replace('#[.*+?^$|(){}\[\]\\\\/~]#', '\\\\$0', $match[0]);

                // `.` and `~` are decoded before a path is read, and `/` separates its segments.
                if (str_contains('.~/', $match[0])) {
                    return $quoted;
                }

                $bytes = '';

                foreach (str_split($match[0]) as $byte) {
                    $bytes .= '%'.strtr(bin2hex($byte), ['a' => '[Aa]', 'b' => '[Bb]', 'c' => '[Cc]', 'd' => '[Dd]', 'e' => '[Ee]', 'f' => '[Ff]']);
                }

                return '(?:'.$quoted.'|'.$bytes.')';
            },
            $literal,
        );
    }

    /**
     * The path the application is served under, escaped for a pattern: empty at the root of a
     * host, `\/app` for an application that answers at `https://example.test/app`. The URL
     * generator reads the router as it is built, so where the routes cannot be read the root of
     * the host stands in.
     */
    private function basePath(): string
    {
        try {
            $path = (string) parse_url(URL::to('/'), PHP_URL_PATH);
        } catch (Throwable) {
            $path = '';
        }

        return $this->escaped(rtrim($path, '/'));
    }

    private function redactPatterns(string $url, string $replacement): string
    {
        foreach ($this->patterns() as $pattern) {
            $url = preg_replace($pattern, $replacement, $url) ?? $replacement;
        }

        return $url;
    }

    /**
     * The host's patterns, each refused with its own wording when PCRE cannot compile it, so a
     * typo in `privacy.redact.patterns` names itself instead of failing somewhere in a request.
     *
     * @return list<string>
     */
    private function patterns(): array
    {
        $patterns = Config::stringList('matomo-analytics.privacy.redact.patterns');

        foreach ($patterns as $pattern) {
            $reason = $this->compileError($pattern);

            if ($reason !== null) {
                throw new InvalidArgumentException(sprintf(
                    'matomo-analytics.privacy.redact.patterns holds [%s], which is no valid regular expression: %s',
                    $pattern,
                    $reason,
                ));
            }
        }

        return $patterns;
    }

    /**
     * Why PCRE refuses `$pattern`, or null where it compiles.
     *
     * The warning is caught by a handler of its own around this one call. Read through
     * error_get_last() after silencing it, the reason depends on the application's error handler: one
     * that counts a silenced warning as handled leaves nothing to read.
     */
    private function compileError(string $pattern): ?string
    {
        $warning = null;

        set_error_handler(static function (int $level, string $message) use (&$warning): bool {
            $warning = $message;

            return true;
        });

        try {
            $compiles = preg_match($pattern, '') !== false;
        } finally {
            restore_error_handler();
        }

        return $compiles ? null : ($warning ?? preg_last_error_msg());
    }

    /**
     * The domains in `privacy.redact.base_domains`, lowercased: a list in a published config, or
     * the comma-separated value of `MATOMO_REDACT_BASE_DOMAINS`. A leading `*.` or `.` is
     * dropped, so `*.example.test` names `example.test`. An entry that is still no domain name is
     * refused with its own wording, as a pattern PCRE cannot compile is.
     *
     * @return list<string>
     */
    private function baseDomains(): array
    {
        $value = ConfigFacade::get('matomo-analytics.privacy.redact.base_domains');
        $entries = is_string($value) ? explode(',', $value) : (is_array($value) ? $value : []);
        $domains = [];

        foreach ($entries as $entry) {
            if (! is_string($entry)) {
                continue;
            }

            $domain = strtolower(trim($entry));
            $domain = str_starts_with($domain, '*.') ? substr($domain, 2) : ltrim($domain, '.');

            if ($domain === '') {
                continue;
            }

            if (preg_match(self::DOMAIN_NAME, $domain) !== 1) {
                throw new InvalidArgumentException(sprintf(
                    'matomo-analytics.privacy.redact.base_domains holds [%s], which is no domain name: name the domain alone, as example.test, without a scheme, a port or a path',
                    trim($entry),
                ));
            }

            if (! in_array($domain, $domains, true)) {
                $domains[] = $domain;
            }
        }

        return $domains;
    }

    /**
     * The entries of `privacy.redact.kept_labels`, lowercased: a list in a published config, or the
     * comma-separated value of `MATOMO_REDACT_KEPT_LABELS`. Each names what stands in front of a
     * base domain in a host of the application itself, `app` for `app.example.test` or `eu.app`
     * for `eu.app.example.test`. An entry that is no such name is refused with its own wording, as
     * a base domain is. Read only while a base domain is set, because only then does it keep
     * anything.
     *
     * @return list<string>
     */
    private function keptLabels(): array
    {
        $value = ConfigFacade::get('matomo-analytics.privacy.redact.kept_labels');
        $entries = is_string($value) ? explode(',', $value) : (is_array($value) ? $value : []);
        $labels = [];

        foreach ($entries as $entry) {
            if (! is_string($entry)) {
                continue;
            }

            $label = strtolower(trim($entry));

            if ($label === '') {
                continue;
            }

            if (preg_match(self::DOMAIN_NAME, $label) !== 1) {
                throw new InvalidArgumentException(sprintf(
                    'matomo-analytics.privacy.redact.kept_labels holds [%s], which is no label: name what stands in front of a base domain, as app for app.example.test',
                    trim($entry),
                ));
            }

            if (! in_array($label, $labels, true)) {
                $labels[] = $label;
            }
        }

        return $labels;
    }
}
