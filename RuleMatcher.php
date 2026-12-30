<?php

namespace dokuwiki\plugin\noagent;

/**
 * Parses and matches User-Agent and language redirect rules.
 *
 * Rule syntax (one per line, blank lines and lines starting with '#' are ignored):
 *   <ua-regex> <target>
 *   lang:<code1,code2,...> <ua-regex> <target>
 *
 * Patterns are matched case-insensitively with Unicode mode ('/.../ui'), matching
 * DokuWiki's own regex settings.
 */
class RuleMatcher
{
    /** Hard cap on User-Agent bytes inspected when matching rules */
    public const MAX_USER_AGENT_BYTES = 1024;

    /** Hard cap on Accept-Language bytes inspected when parsing preferences */
    public const MAX_ACCEPT_LANGUAGE_BYTES = 512;

    /** Hard cap on comma-separated Accept-Language tokens inspected */
    public const MAX_ACCEPT_LANGUAGE_ENTRIES = 32;

    /** Maximum distinct raw rules configurations kept in memory */
    private const MAX_RULES_CACHE_ENTRIES = 32;

    /** @var array<string, array<int, array{pattern: string, target: string, langs: string[]}>> */
    private static array $parsedRulesCache = [];

    /**
     * Parse raw multi-line rules configuration into structured rule definitions.
     *
     * Lines that are malformed or contain an invalid regular expression are skipped
     * so a bad edit cannot break the wiki. Results are memoized per raw config string.
     *
     * @param string $raw raw configuration string
     * @return array<int, array{pattern: string, target: string, langs: string[]}>
     */
    public static function parseRules(string $raw): array
    {
        if (isset(self::$parsedRulesCache[$raw])) {
            return self::$parsedRulesCache[$raw];
        }

        $rules = [];
        $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $langs = [];
            if (preg_match('/^lang:(\S+)\s+(.+)$/i', $line, $langMatch)) {
                $langs = self::normalizeLangList($langMatch[1]);
                if ($langs === []) {
                    continue;
                }
                $line = trim($langMatch[2]);
            }

            if (!preg_match('/^(.+?)\s+(\S+)$/', $line, $parts)) {
                continue;
            }

            $pattern = trim($parts[1]);
            $target = $parts[2];

            if ($pattern === '' || !self::isValidRegex($pattern)) {
                continue;
            }

            $rules[] = [
                'pattern' => $pattern,
                'target' => $target,
                'langs' => $langs,
            ];
        }

        if (count(self::$parsedRulesCache) >= self::MAX_RULES_CACHE_ENTRIES) {
            $oldestKey = array_key_first(self::$parsedRulesCache);
            if ($oldestKey !== null) {
                unset(self::$parsedRulesCache[$oldestKey]);
            }
        }
        self::$parsedRulesCache[$raw] = $rules;

        return $rules;
    }

    /**
     * Check whether any parsed rule uses an explicit language filter.
     *
     * @param array<int, array{pattern: string, target: string, langs: string[]}> $rules
     * @return bool
     */
    public static function hasLanguageDependentRules(array $rules): bool
    {
        foreach ($rules as $rule) {
            if (!empty($rule['langs'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Validate an external http(s):// redirect target URL.
     *
     * Rejects control characters, whitespace, non-http(s) schemes, and URLs without a host.
     *
     * @param string $target
     * @return bool
     */
    public static function isValidExternalUrl(string $target): bool
    {
        if (!preg_match('#^https?://#i', $target) || preg_match('/[\x00-\x20\x7F]/', $target)) {
            return false;
        }

        $parts = parse_url($target);
        if (!is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = (string)($parts['host'] ?? '');

        return ($scheme === 'http' || $scheme === 'https') && $host !== '';
    }

    /**
     * Bound a User-Agent string to MAX_USER_AGENT_BYTES on a valid UTF-8 boundary
     * and scrub invalid byte sequences so /.../ui matching cannot fail with PREG_BAD_UTF8_ERROR.
     *
     * @param string $userAgent
     * @return string
     */
    public static function normalizeUserAgent(string $userAgent): string
    {
        if ($userAgent === '') {
            return '';
        }

        $ua = function_exists('mb_strcut')
            ? mb_strcut($userAgent, 0, self::MAX_USER_AGENT_BYTES, 'UTF-8')
            : substr($userAgent, 0, self::MAX_USER_AGENT_BYTES);

        if (function_exists('mb_scrub')) {
            $ua = mb_scrub($ua, 'UTF-8');
        } elseif (preg_match('//u', $ua) !== 1) {
            $scrubbed = function_exists('iconv') ? @iconv('UTF-8', 'UTF-8//IGNORE', $ua) : false;
            $ua = is_string($scrubbed) ? $scrubbed : (preg_replace('/[^\x09\x0A\x0D\x20-\x7E]/', '?', $ua) ?? '');
        }

        if (strlen($ua) > self::MAX_USER_AGENT_BYTES) {
            return function_exists('mb_strcut')
                ? mb_strcut($ua, 0, self::MAX_USER_AGENT_BYTES, 'UTF-8')
                : substr($ua, 0, self::MAX_USER_AGENT_BYTES);
        }

        return $ua;
    }

    /**
     * Check whether a regex pattern (without delimiters) compiles under /.../ui.
     *
     * @param string $pattern
     * @return bool
     */
    public static function isValidRegex(string $pattern): bool
    {
        return @preg_match('/' . $pattern . '/ui', '') !== false;
    }

    /**
     * Parse an HTTP Accept-Language header into an ordered map of language tag => quality.
     *
     * Tags are lowercased with underscores normalized to hyphens, sorted by quality descending
     * while preserving input order for ties. Tags with q=0 and wildcards ('*') are omitted.
     * Input is capped to MAX_ACCEPT_LANGUAGE_BYTES and MAX_ACCEPT_LANGUAGE_ENTRIES.
     *
     * @param string $header raw HTTP_ACCEPT_LANGUAGE value
     * @return array<string, float>
     */
    public static function parseAcceptLanguage(string $header): array
    {
        if (strlen($header) > self::MAX_ACCEPT_LANGUAGE_BYTES) {
            $header = substr($header, 0, self::MAX_ACCEPT_LANGUAGE_BYTES);
            $lastComma = strrpos($header, ',');
            if ($lastComma === false) {
                return [];
            }
            $header = substr($header, 0, $lastComma);
        }

        if (trim($header) === '') {
            return [];
        }

        $langs = [];
        $seen = [];
        $entries = array_slice(
            explode(',', $header, self::MAX_ACCEPT_LANGUAGE_ENTRIES + 1),
            0,
            self::MAX_ACCEPT_LANGUAGE_ENTRIES
        );

        foreach ($entries as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }

            $segments = array_map(trim(...), explode(';', $entry));
            $tag = strtolower(str_replace('_', '-', array_shift($segments)));

            if ($tag === '' || $tag === '*' || !preg_match('/^[a-z]{1,8}(?:-[a-z0-9]{1,8})*$/', $tag)) {
                continue;
            }

            if (isset($seen[$tag])) {
                continue;
            }
            $seen[$tag] = true;

            $q = 1.0;
            $valid = true;
            foreach ($segments as $param) {
                if ($param === '') {
                    continue;
                }
                if (preg_match('/^q\s*=\s*(\d+(?:\.\d+)?)$/i', $param, $qMatch)) {
                    $q = (float)$qMatch[1];
                    if ($q < 0.0 || $q > 1.0) {
                        $valid = false;
                    }
                    break;
                }
            }

            if ($valid && $q > 0.0) {
                $langs[$tag] = $q;
            }
        }

        uasort($langs, static fn(float $a, float $b): int => $b <=> $a);

        return $langs;
    }

    /**
     * Find the winning rule for a User-Agent and visitor language preferences.
     *
     * Rules are evaluated top-to-bottom. Among consecutive language-filtered rules whose
     * User-Agent pattern matches before an unconditional matching rule, the best language
     * match (highest quality, then most specific tag, then earliest rule) wins.
     *
     * When $preferredLangs is a callable, it is invoked lazily at most once and only if
     * a language-filtered rule matches the User-Agent.
     *
     * @param array<int, array{pattern: string, target: string, langs: string[]}> $rules
     * @param string $userAgent visitor User-Agent string
     * @param array<string, float>|callable(): array<string, float> $preferredLangs ordered tag => quality map
     *                                                                              or lazy provider
     * @return array{pattern: string, target: string, langs: string[]}|null
     */
    public static function match(array $rules, string $userAgent, array|callable $preferredLangs = []): ?array
    {
        $userAgent = self::normalizeUserAgent($userAgent);
        if ($userAgent === '') {
            return null;
        }

        $bestLangRule = null;
        $bestLangScore = null;
        $langsResolved = !is_callable($preferredLangs);
        $resolvedLangs = $langsResolved ? $preferredLangs : [];

        foreach ($rules as $rule) {
            if (@preg_match('/' . $rule['pattern'] . '/ui', $userAgent) !== 1) {
                continue;
            }

            if ($rule['langs'] === []) {
                return $bestLangRule ?? $rule;
            }

            if (!$langsResolved) {
                $resolved = $preferredLangs();
                $resolvedLangs = is_array($resolved) ? $resolved : [];
                $langsResolved = true;
            }

            $score = self::scoreLanguageMatch($rule['langs'], $resolvedLangs);
            if ($score !== null && ($bestLangScore === null || self::isBetterScore($score, $bestLangScore))) {
                $bestLangRule = $rule;
                $bestLangScore = $score;
            }
        }

        return $bestLangRule;
    }

    /**
     * Normalize a comma-separated list of language tags from a lang: prefix.
     *
     * @param string $raw
     * @return string[]
     */
    protected static function normalizeLangList(string $raw): array
    {
        $langs = [];
        foreach (explode(',', $raw) as $item) {
            $tag = strtolower(str_replace('_', '-', trim($item)));
            if ($tag !== '' && preg_match('/^[a-z]{1,8}(?:-[a-z0-9]{1,8})*$/', $tag)) {
                $langs[] = $tag;
            }
        }
        return array_values(array_unique($langs));
    }

    /**
     * Score how well a rule's language list matches the visitor's preferred languages.
     *
     * Returns [quality, specificity] where exact tag matches get PHP_INT_MAX specificity
     * and prefix matches (e.g. rule 'zh' matching 'zh-cn') get the rule tag length.
     *
     * @param string[] $ruleLangs
     * @param array<string, float> $preferredLangs
     * @return array{0: float, 1: int}|null
     */
    protected static function scoreLanguageMatch(array $ruleLangs, array $preferredLangs): ?array
    {
        $best = null;

        foreach ($preferredLangs as $visitorTag => $q) {
            foreach ($ruleLangs as $ruleTag) {
                if ($visitorTag === $ruleTag) {
                    $candidate = [$q, PHP_INT_MAX];
                } elseif (str_starts_with($visitorTag, $ruleTag . '-')) {
                    $candidate = [$q, strlen($ruleTag)];
                } else {
                    continue;
                }

                if ($best === null || self::isBetterScore($candidate, $best)) {
                    $best = $candidate;
                }
            }
        }

        return $best;
    }

    /**
     * Compare two [quality, specificity] language match scores.
     *
     * @param array{0: float, 1: int} $candidate
     * @param array{0: float, 1: int} $current
     * @return bool
     */
    protected static function isBetterScore(array $candidate, array $current): bool
    {
        if ($candidate[0] !== $current[0]) {
            return $candidate[0] > $current[0];
        }
        return $candidate[1] > $current[1];
    }
}
