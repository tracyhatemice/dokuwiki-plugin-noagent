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
    /**
     * Parse raw multi-line rules configuration into structured rule definitions.
     *
     * Lines that are malformed or contain an invalid regular expression are skipped
     * so a bad edit cannot break the wiki.
     *
     * @param string $raw raw configuration string
     * @return array<int, array{pattern: string, target: string, langs: string[]}>
     */
    public static function parseRules(string $raw): array
    {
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

        return $rules;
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
     *
     * @param string $header raw HTTP_ACCEPT_LANGUAGE value
     * @return array<string, float>
     */
    public static function parseAcceptLanguage(string $header): array
    {
        if (trim($header) === '') {
            return [];
        }

        $langs = [];
        $seen = [];

        foreach (explode(',', $header) as $entry) {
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
     * @param array<int, array{pattern: string, target: string, langs: string[]}> $rules
     * @param string $userAgent visitor User-Agent string
     * @param array<string, float> $preferredLangs ordered language tag => quality map
     * @return array{pattern: string, target: string, langs: string[]}|null
     */
    public static function match(array $rules, string $userAgent, array $preferredLangs = []): ?array
    {
        if ($userAgent === '') {
            return null;
        }

        $bestLangRule = null;
        $bestLangScore = null;

        foreach ($rules as $rule) {
            if (@preg_match('/' . $rule['pattern'] . '/ui', $userAgent) !== 1) {
                continue;
            }

            if ($rule['langs'] === []) {
                return $bestLangRule ?? $rule;
            }

            $score = self::scoreLanguageMatch($rule['langs'], $preferredLangs);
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
