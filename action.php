<?php

use dokuwiki\Extension\ActionPlugin;
use dokuwiki\Extension\Event;
use dokuwiki\Extension\EventHandler;
use dokuwiki\plugin\noagent\RuleMatcher;

/**
 * DokuWiki Plugin noagent (Action Component)
 *
 * Redirects visitors based on their User-Agent and preferred language, with optional
 * automatic integration with the Translation plugin.
 *
 * @license GPL 2 http://www.gnu.org/licenses/gpl-2.0.html
 * @author  tracyhatemice <tracyhatemice@users.noreply.github.com>
 */
class action_plugin_noagent extends ActionPlugin
{
    /** @var object|false|null cached translation helper (false = not loaded yet) */
    protected $translationHelper = false;

    /** @inheritDoc */
    public function register(EventHandler $controller)
    {
        $controller->register_hook('ACTION_ACT_PREPROCESS', 'BEFORE', $this, 'handleRedirect', null, 100);
        $controller->register_hook('ACTION_HEADERS_SEND', 'BEFORE', $this, 'handleHeadersSend');
        $controller->register_hook('ACTION_EXPORT_POSTPROCESS', 'BEFORE', $this, 'handleExportPostprocess');
    }

    /**
     * Inject a translation helper instance (mainly for testing).
     *
     * @param object|null $helper
     * @return void
     */
    public function setTranslationHelper(?object $helper): void
    {
        $this->translationHelper = $helper;
    }

    /**
     * Redirect matching visitors before DokuWiki dispatches the action.
     *
     * Registered at sequence 100 on ACTION_ACT_PREPROCESS BEFORE so default-sequence
     * hooks (e.g. crawler/ACL 404 guards) can refuse requests first while still
     * running before any action preProcess() side effects.
     *
     * @see https://www.dokuwiki.org/devel:events:ACTION_ACT_PREPROCESS
     * @param Event $event Event object, data is the normalized action name
     * @param mixed $param optional parameter passed when event was registered
     * @return void
     */
    public function handleRedirect(Event $event, $param)
    {
        $act = act_clean($event->data);
        $url = $this->resolveRedirectUrl($act);
        if ($url === null) {
            return;
        }

        $rules = RuleMatcher::parseRules((string)$this->getConf('rules'));
        $this->sendVaryHeader($this->getVaryTokens($rules));
        $this->sendHeader('Cache-Control: private, no-store');
        $this->sendHeader('Pragma: no-cache');
        $this->sendStatus(302);
        $event->preventDefault();
        $event->stopPropagation();
        $this->redirect($url);
    }

    /**
     * Merge Vary headers into non-redirected export responses when rules are configured.
     *
     * @see https://www.dokuwiki.org/devel:events:ACTION_EXPORT_POSTPROCESS
     * @param Event $event Event object, data contains associative 'headers' map
     * @param mixed $param optional parameter passed when event was registered
     * @return void
     */
    public function handleExportPostprocess(Event $event, $param)
    {
        if (!is_array($event->data) || !isset($event->data['headers']) || !is_array($event->data['headers'])) {
            return;
        }

        $rules = RuleMatcher::parseRules((string)$this->getConf('rules'));
        if ($rules === []) {
            return;
        }

        $existingVary = [];
        foreach ($event->data['headers'] as $name => $value) {
            if (is_string($name) && strcasecmp($name, 'Vary') === 0) {
                if (is_string($value)) {
                    $existingVary[] = 'Vary: ' . $value;
                }
                unset($event->data['headers'][$name]);
            }
        }

        $event->data['headers']['Vary'] = $this->mergeVaryTokens($existingVary, $this->getVaryTokens($rules));
    }

    /**
     * Merge Vary headers into non-redirected HTML responses when rules are configured
     * so shared caches do not serve a normal response to a User-Agent that should redirect.
     *
     * @see https://www.dokuwiki.org/devel:events:ACTION_HEADERS_SEND
     * @param Event $event Event object, data is the outgoing header list
     * @param mixed $param optional parameter passed when event was registered
     * @return void
     */
    public function handleHeadersSend(Event $event, $param)
    {
        if (!is_array($event->data)) {
            return;
        }

        $rules = RuleMatcher::parseRules((string)$this->getConf('rules'));
        if ($rules === []) {
            return;
        }

        $event->data = $this->mergeVaryInHeaderList($event->data, $this->getVaryTokens($rules));
    }

    /**
     * Resolve the redirect URL for the current request, or null if no redirect applies.
     *
     * @param string|null $act optional action name override (defaults to global $ACT)
     * @return string|null
     */
    public function resolveRedirectUrl(?string $act = null): ?string
    {
        global $ID, $ACT, $INPUT;

        $act = act_clean($act ?? $ACT);
        if ($this->shouldSkipAction($act)) {
            return null;
        }

        $rules = RuleMatcher::parseRules((string)$this->getConf('rules'));
        if ($rules === []) {
            return null;
        }

        $userAgent = $INPUT->server->str('HTTP_USER_AGENT');
        if ($userAgent === '') {
            return null;
        }

        $currentId = (string)$ID;
        if ($this->isExcludedPage($currentId)) {
            return null;
        }

        $rule = RuleMatcher::match(
            $rules,
            $userAgent,
            fn(): array => $this->getPreferredLanguages($currentId)
        );
        if ($rule === null) {
            return null;
        }

        return $this->resolveTargetUrl($rule, $currentId);
    }

    /**
     * Whether the current page matches the exclude_pages regex setting.
     *
     * Matched against ':' . $id under /.../ui, the same way DokuWiki applies hidepages.
     *
     * @param string $id
     * @return bool
     */
    public function isExcludedPage(string $id): bool
    {
        $pattern = (string)$this->getConf('exclude_pages');
        if ($pattern === '') {
            return false;
        }

        return @preg_match('/' . $pattern . '/ui', ':' . $id) === 1;
    }

    /**
     * Whether redirecting should be skipped for the current action.
     *
     * Always exempts logout so matched non-admin users can sign out, in addition
     * to administrator exemptions.
     *
     * @param string $act normalized action name
     * @return bool
     */
    protected function shouldSkipAction(string $act): bool
    {
        if ($act === 'logout') {
            return true;
        }

        return $this->shouldSkipAdmin($act);
    }

    /**
     * Whether redirecting should be skipped for administrator access.
     *
     * Always exempts the admin action for logged-in administrators so a misconfigured
     * rule cannot lock them out of the Configuration Manager. When skip_admin is enabled,
     * logged-in administrators are skipped on all actions and ?do=login is also allowed.
     *
     * @param string $act normalized action name
     * @return bool
     */
    protected function shouldSkipAdmin(string $act): bool
    {
        if ($this->getConf('skip_admin')) {
            if ($act === 'login' || auth_isadmin()) {
                return true;
            }
        }

        return $act === 'admin' && auth_isadmin();
    }

    /**
     * Determine visitor language preferences for matching lang: rules.
     *
     * Uses HTTP_ACCEPT_LANGUAGE when present; otherwise falls back to the current
     * page's language namespace from the Translation plugin if available.
     *
     * @param string $currentId
     * @return array<string, float>
     */
    protected function getPreferredLanguages(string $currentId): array
    {
        global $INPUT;

        $header = $INPUT->server->str('HTTP_ACCEPT_LANGUAGE');
        $langs = RuleMatcher::parseAcceptLanguage($header);
        if ($langs !== []) {
            return $langs;
        }

        $helper = $this->getTranslationHelper();
        if ($helper !== null && method_exists($helper, 'getLangPart')) {
            $pageLang = strtolower(str_replace('_', '-', (string)$helper->getLangPart($currentId)));
            if ($pageLang !== '') {
                return [$pageLang => 1.0];
            }
        }

        return [];
    }

    /**
     * Turn a matched rule's target into an absolute URL, or null if already on that target.
     *
     * @param array{pattern: string, target: string, langs: string[]} $rule
     * @param string $currentId
     * @return string|null
     */
    protected function resolveTargetUrl(array $rule, string $currentId): ?string
    {
        $target = $rule['target'];

        if (preg_match('#^https?://#i', $target)) {
            return RuleMatcher::isValidExternalUrl($target) ? $target : null;
        }

        $fragment = '';
        $hashPos = strpos($target, '#');
        if ($hashPos !== false) {
            $fragment = substr($target, $hashPos + 1);
            $pagePart = substr($target, 0, $hashPos);
        } else {
            $pagePart = $target;
        }

        $basePage = cleanID($pagePart);
        if ($basePage === '' || $currentId === $basePage) {
            return null;
        }

        if ($this->getConf('use_translation') && $rule['langs'] === []) {
            $targetPage = $this->translateTargetPage($basePage, $currentId);
            if ($targetPage === null) {
                return null;
            }
        } else {
            $targetPage = $basePage;
        }

        if ($currentId === $targetPage) {
            return null;
        }

        $url = wl($targetPage, '', true, '&');
        if ($fragment !== '') {
            $url .= '#' . rawurlencode($fragment);
        }

        return $url;
    }

    /**
     * Resolve an internal target page using the optional Translation plugin.
     *
     * Returns null when the visitor is already viewing another translation of the
     * target page, so switching languages on the target page does not cause a loop.
     *
     * @param string $basePage cleaned base page ID
     * @param string $currentId current page ID
     * @return string|null resolved page ID, or null to suppress redirect
     */
    protected function translateTargetPage(string $basePage, string $currentId): ?string
    {
        global $INPUT;

        $helper = $this->getTranslationHelper();
        if ($helper === null) {
            return $basePage;
        }

        // Respect targets that already explicitly live in a language namespace
        if (method_exists($helper, 'getTransParts')) {
            [$targetLang, $idPart] = $helper->getTransParts($basePage);
            if ($targetLang !== '') {
                return $basePage;
            }
            if ($idPart === '') {
                $idPart = $basePage;
            }
        } else {
            $idPart = $basePage;
        }

        // Allow switching to any other translation of the target page without looping
        if (method_exists($helper, 'getLangPart') && method_exists($helper, 'buildTransID')) {
            $currentLang = (string)$helper->getLangPart($currentId);
            if ($currentLang !== '') {
                [$expectedCurrent] = $helper->buildTransID($currentLang, $idPart);
                if (cleanID((string)$expectedCurrent) === $currentId) {
                    return null;
                }
            }
        }

        $lc = false;
        if (trim($INPUT->server->str('HTTP_ACCEPT_LANGUAGE')) !== '' && method_exists($helper, 'getBrowserLang')) {
            $lc = $helper->getBrowserLang();
        }
        if ((!is_string($lc) || $lc === '') && method_exists($helper, 'getLangPart')) {
            $pageLang = (string)$helper->getLangPart($currentId);
            if ($pageLang !== '') {
                $lc = $pageLang;
            }
        }

        if (!is_string($lc) || $lc === '' || !method_exists($helper, 'buildTransID')) {
            return $basePage;
        }

        [$translatedPage] = $helper->buildTransID($lc, $idPart);
        $translatedId = cleanID((string)$translatedPage);
        if ($translatedId === '') {
            return $basePage;
        }

        // Fall back to the base page when the translated target is hidden, unreadable, or missing
        if (
            !isHiddenPage($translatedId)
            && auth_quickaclcheck($translatedId) >= AUTH_READ
            && (page_exists($translatedId) || !page_exists($basePage))
        ) {
            return $translatedId;
        }

        return $basePage;
    }

    /**
     * Determine which request headers affect redirect decisions for the given rule set.
     *
     * @param array<int, array{pattern: string, target: string, langs: string[]}> $rules
     * @return string[]
     */
    protected function getVaryTokens(array $rules): array
    {
        $tokens = ['User-Agent'];
        if (RuleMatcher::hasLanguageDependentRules($rules) || (bool)$this->getConf('use_translation')) {
            $tokens[] = 'Accept-Language';
        }
        return $tokens;
    }

    /**
     * Merge required Vary tokens with any existing Vary headers in a header list.
     *
     * @param string[] $existingHeaders
     * @param string[] $requiredTokens
     * @return string merged Vary header value
     */
    protected function mergeVaryTokens(array $existingHeaders, array $requiredTokens): string
    {
        $tokens = [];
        $seen = [];

        foreach ($existingHeaders as $header) {
            if (!is_string($header) || !preg_match('/^Vary\s*:(.*)$/i', $header, $match)) {
                continue;
            }
            foreach (explode(',', $match[1]) as $token) {
                $token = trim($token);
                if ($token === '') {
                    continue;
                }
                if ($token === '*') {
                    return '*';
                }
                $key = strtolower($token);
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $tokens[] = $token;
                }
            }
        }

        foreach ($requiredTokens as $token) {
            $key = strtolower($token);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $tokens[] = $token;
            }
        }

        return implode(', ', $tokens);
    }

    /**
     * Merge required Vary tokens into an ACTION_HEADERS_SEND header list.
     *
     * @param string[] $headers
     * @param string[] $requiredTokens
     * @return string[]
     */
    protected function mergeVaryInHeaderList(array $headers, array $requiredTokens): array
    {
        $mergedValue = $this->mergeVaryTokens($headers, $requiredTokens);
        $result = [];
        $replaced = false;

        foreach ($headers as $header) {
            if (is_string($header) && preg_match('/^Vary\s*:/i', $header)) {
                if (!$replaced) {
                    $result[] = 'Vary: ' . $mergedValue;
                    $replaced = true;
                }
                continue;
            }
            $result[] = $header;
        }

        if (!$replaced) {
            $result[] = 'Vary: ' . $mergedValue;
        }

        return $result;
    }

    /**
     * Emit a merged Vary response header combining any previously queued Vary headers.
     *
     * @param string[] $tokens
     * @return void
     */
    protected function sendVaryHeader(array $tokens): void
    {
        $merged = $this->mergeVaryTokens($this->getSentHeaders(), $tokens);
        $this->sendHeader('Vary: ' . $merged, true);
    }

    /**
     * Send an HTTP response header when headers have not yet been sent.
     *
     * @param string $header
     * @param bool $replace
     * @return void
     */
    protected function sendHeader(string $header, bool $replace = true): void
    {
        if (!headers_sent()) {
            header($header, $replace);
        }
    }

    /**
     * Send an HTTP response status code.
     *
     * @param int $status
     * @return void
     */
    protected function sendStatus(int $status): void
    {
        if (!headers_sent()) {
            http_status($status);
        }
    }

    /**
     * Send an HTTP redirect via DokuWiki core.
     *
     * @param string $url
     * @return void
     */
    protected function redirect(string $url): void
    {
        send_redirect($url);
    }

    /**
     * Return the list of response headers already queued by PHP.
     *
     * @return string[]
     */
    protected function getSentHeaders(): array
    {
        return headers_list();
    }

    /**
     * Load the sibling Translation helper plugin on demand.
     *
     * @return object|null
     */
    protected function getTranslationHelper(): ?object
    {
        if ($this->translationHelper === false) {
            $helper = plugin_load('helper', 'translation');
            $this->translationHelper = is_object($helper) ? $helper : null;
        }
        return $this->translationHelper;
    }
}
