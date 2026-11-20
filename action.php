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
        $controller->register_hook('DOKUWIKI_STARTED', 'BEFORE', $this, 'handleRedirect');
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
     * @see https://www.dokuwiki.org/devel:events:DOKUWIKI_STARTED
     * @param Event $event Event object
     * @param mixed $param optional parameter passed when event was registered
     * @return void
     */
    public function handleRedirect(Event $event, $param)
    {
        $url = $this->resolveRedirectUrl();
        if ($url === null) {
            return;
        }

        http_status(302);
        send_redirect($url);
    }

    /**
     * Resolve the redirect URL for the current request, or null if no redirect applies.
     *
     * @return string|null
     */
    public function resolveRedirectUrl(): ?string
    {
        global $ID, $ACT, $INPUT;

        $act = act_clean($ACT);
        if ($this->shouldSkipAdmin($act)) {
            return null;
        }

        $currentId = (string)$ID;
        if ($this->isExcludedPage($currentId)) {
            return null;
        }

        $userAgent = $INPUT->server->str('HTTP_USER_AGENT');
        if ($userAgent === '') {
            return null;
        }

        $rules = RuleMatcher::parseRules((string)$this->getConf('rules'));
        if ($rules === []) {
            return null;
        }

        $preferredLangs = $this->getPreferredLanguages($currentId);
        $rule = RuleMatcher::match($rules, $userAgent, $preferredLangs);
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
            return $target;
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

        $lc = method_exists($helper, 'getBrowserLang') ? $helper->getBrowserLang() : false;
        if ($lc === false && method_exists($helper, 'getLangPart')) {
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

        // Fall back to the base page when the translated target does not exist yet
        if (page_exists($translatedId) || !page_exists($basePage)) {
            return $translatedId;
        }

        return $basePage;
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
