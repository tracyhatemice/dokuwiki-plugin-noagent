<?php

namespace dokuwiki\plugin\noagent\test;

use action_plugin_noagent;
use DokuWikiTest;
use TestRequest;
use TestResponse;

/**
 * Tests for the action component of the noagent plugin
 *
 * @group plugin_noagent
 * @group plugins
 */
class ActionTest extends DokuWikiTest
{
    protected $pluginsEnabled = ['noagent'];

    protected const CHROME = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) '
        . 'Chrome/129.0.0.0 Safari/537.36';
    protected const INAPP = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 '
        . '(KHTML, like Gecko) Mobile/15E148 InAppBrowser/2.1';
    protected const VIVALDI = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) '
        . 'Chrome/129.0.0.0 Safari/537.36 Vivaldi/6.9.3447.54';

    /**
     * Run a request against doku.php with the given headers, config, and optional fake translation helper.
     *
     * @param string $query query string without leading '?'
     * @param string $agent HTTP User-Agent
     * @param array $config plugin configuration overrides
     * @param string $acceptLang HTTP Accept-Language
     * @param object|null $translationHelper optional stub translation helper
     * @param array<string, string> $serverVars additional $_SERVER entries (e.g. REMOTE_USER)
     * @return TestResponse
     */
    protected function request(
        string $query,
        string $agent = self::CHROME,
        array $config = [],
        string $acceptLang = '',
        ?object $translationHelper = null,
        array $serverVars = []
    ): TestResponse {
        global $conf;
        $conf['plugin']['noagent'] = $config;

        /** @var action_plugin_noagent $plugin */
        $plugin = plugin_load('action', 'noagent');
        $plugin->loadConfig();
        $plugin->setTranslationHelper($translationHelper);

        $request = new TestRequest();
        $request->setServer('HTTP_USER_AGENT', $agent);
        if ($acceptLang !== '') {
            $request->setServer('HTTP_ACCEPT_LANGUAGE', $acceptLang);
        }
        foreach ($serverVars as $key => $value) {
            $request->setServer($key, $value);
        }

        return $request->get([], '/doku.php?' . $query);
    }

    /**
     * Create a stub matching splitbrain/dokuwiki-plugin-translation's helper API.
     *
     * @param string|false $browserLang return value of getBrowserLang()
     * @param string[] $translations configured non-default language codes
     * @param string $tns translation namespace prefix (e.g. '' or 'docs:')
     * @return object
     */
    protected function makeTranslationStub(
        string|false $browserLang,
        array $translations = ['zh', 'ja', 'fr'],
        string $tns = ''
    ): object {
        return new class ($browserLang, $translations, $tns) {
            /** @var string|false */
            private $browserLang;
            /** @var string[] */
            private array $translations;
            private string $tns;

            public function __construct(string|false $browserLang, array $translations, string $tns)
            {
                $this->browserLang = $browserLang;
                $this->translations = $translations;
                $this->tns = $tns;
            }

            public function getBrowserLang()
            {
                return $this->browserLang;
            }

            public function getLangPart(string $id): string
            {
                return $this->getTransParts($id)[0];
            }

            public function getTransParts(string $id): array
            {
                if ($this->tns !== '' && str_starts_with($id, $this->tns)) {
                    $id = substr($id, strlen($this->tns));
                }
                $parts = explode(':', $id, 2);
                if (count($parts) === 2 && in_array($parts[0], $this->translations, true)) {
                    return [$parts[0], $parts[1]];
                }
                return ['', $id];
            }

            public function buildTransID(string $lng, string $idpart): array
            {
                if ($lng === '') {
                    return [':' . $this->tns . $idpart, ''];
                }
                return [':' . $this->tns . $lng . ':' . $idpart, $lng];
            }
        };
    }

    public function testEmptyDefaultRulesRedirectNobody(): void
    {
        $response = $this->request('id=wiki:syntax', self::INAPP);

        $this->assertSame([], $response->getData('send_redirect'));
    }

    public function testMatchingUserAgentRedirectsToTarget(): void
    {
        $response = $this->request('id=wiki:syntax', self::INAPP, ['rules' => 'InAppBrowser unsupported']);

        $this->assertSame([wl('unsupported', '', true, '&')], $response->getData('send_redirect'));
    }

    /**
     * @requires function xdebug_get_headers
     */
    public function testRedirectUses302EvenOnMissingPageWithSend404(): void
    {
        global $conf;
        $conf['send404'] = 1;

        $response = $this->request('id=nonexistent_page', self::INAPP, ['rules' => 'InAppBrowser unsupported']);

        $this->assertEquals(302, $response->getStatusCode());
        $this->assertSame([wl('unsupported', '', true, '&')], $response->getData('send_redirect'));
    }

    public function testNormalBrowserIsNotRedirected(): void
    {
        $response = $this->request('id=wiki:syntax', self::CHROME, ['rules' => 'InAppBrowser unsupported']);

        $this->assertSame([], $response->getData('send_redirect'));
    }

    public function testTargetPageItselfDoesNotLoop(): void
    {
        $response = $this->request('id=unsupported', self::INAPP, ['rules' => 'InAppBrowser unsupported']);

        $this->assertSame([], $response->getData('send_redirect'));
    }

    public function testMultipleRulesVivaldiAndFragmentAndExternalUrl(): void
    {
        $config = [
            'rules' => implode("\n", [
                'InAppBrowser unsupported#browser',
                'Vivaldi wiki:vivaldi_notice',
                'MSIE|Trident\/7\.0 https://browsehappy.com/info',
            ]),
        ];

        $inApp = $this->request('id=wiki:syntax', self::INAPP, $config);
        $this->assertSame([wl('unsupported', '', true, '&') . '#browser'], $inApp->getData('send_redirect'));

        $vivaldi = $this->request('id=wiki:syntax', self::VIVALDI, $config);
        $this->assertSame([wl('wiki:vivaldi_notice', '', true, '&')], $vivaldi->getData('send_redirect'));

        $vivaldiSelf = $this->request('id=wiki:vivaldi_notice', self::VIVALDI, $config);
        $this->assertSame([], $vivaldiSelf->getData('send_redirect'));

        $external = $this->request('id=wiki:syntax', 'Mozilla/5.0 (Windows NT 10.0; Trident/7.0; rv:11.0)', $config);
        $this->assertSame(['https://browsehappy.com/info'], $external->getData('send_redirect'));
    }

    public function testLanguageFilteredRulesUseAcceptLanguage(): void
    {
        $config = [
            'rules' => implode("\n", [
                'lang:zh-tw,zh-hk InAppBrowser zh-tw:unsupported',
                'lang:zh InAppBrowser zh:unsupported',
                'InAppBrowser unsupported',
            ]),
        ];

        $zhCn = $this->request('id=wiki:syntax', self::INAPP, $config, 'zh-CN,zh;q=0.9,en;q=0.8');
        $this->assertSame([wl('zh:unsupported', '', true, '&')], $zhCn->getData('send_redirect'));

        $zhTw = $this->request('id=wiki:syntax', self::INAPP, $config, 'zh-TW,zh;q=0.9');
        $this->assertSame([wl('zh-tw:unsupported', '', true, '&')], $zhTw->getData('send_redirect'));

        $en = $this->request('id=wiki:syntax', self::INAPP, $config, 'en-US,en;q=0.9');
        $this->assertSame([wl('unsupported', '', true, '&')], $en->getData('send_redirect'));

        // Visiting the matched target page does not loop
        $zhSelf = $this->request('id=zh:unsupported', self::INAPP, $config, 'zh-CN');
        $this->assertSame([], $zhSelf->getData('send_redirect'));
    }

    public function testExcludePagesPreventsRedirect(): void
    {
        $config = [
            'rules' => 'InAppBrowser unsupported',
            'exclude_pages' => '^:legal:',
        ];

        $excluded = $this->request('id=legal:privacy', self::INAPP, $config);
        $this->assertSame([], $excluded->getData('send_redirect'));

        $regular = $this->request('id=wiki:syntax', self::INAPP, $config);
        $this->assertSame([wl('unsupported', '', true, '&')], $regular->getData('send_redirect'));
    }

    public function testSkipAdminAndAdminLockoutProtection(): void
    {
        global $USERINFO;

        // Logged-in superuser ('testuser' is superuser in _test/conf/local.php)
        $USERINFO = ['grps' => ['admin']];
        $adminServer = ['REMOTE_USER' => 'testuser'];
        $baseRules = ['rules' => 'InAppBrowser unsupported'];

        // With skip_admin off: regular page still redirects, but ?do=admin is protected
        $regularOff = $this->request(
            'id=wiki:syntax',
            self::INAPP,
            $baseRules + ['skip_admin' => 0],
            '',
            null,
            $adminServer
        );
        $this->assertSame([wl('unsupported', '', true, '&')], $regularOff->getData('send_redirect'));

        $adminOff = $this->request(
            'id=wiki:syntax&do=admin',
            self::INAPP,
            $baseRules + ['skip_admin' => 0],
            '',
            null,
            $adminServer
        );
        $this->assertSame([], $adminOff->getData('send_redirect'));

        // With skip_admin on: logged-in admin is skipped on all pages
        $regularOn = $this->request(
            'id=wiki:syntax',
            self::INAPP,
            $baseRules + ['skip_admin' => 1],
            '',
            null,
            $adminServer
        );
        $this->assertSame([], $regularOn->getData('send_redirect'));

        // Anonymous visitor with skip_admin on: ?do=login is allowed so admin can sign in
        $USERINFO = null;
        $loginOn = $this->request('id=wiki:syntax&do=login', self::INAPP, $baseRules + ['skip_admin' => 1]);
        $this->assertSame([], $loginOn->getData('send_redirect'));
    }

    public function testTranslationPluginResolvesBrowserLanguage(): void
    {
        saveWikiText('unsupported', 'English notice', 'test');
        saveWikiText('zh:unsupported', 'Chinese notice', 'test');

        $stub = $this->makeTranslationStub('zh');
        $response = $this->request('id=wiki:syntax', self::INAPP, ['rules' => 'InAppBrowser unsupported'], '', $stub);

        $this->assertSame([wl('zh:unsupported', '', true, '&')], $response->getData('send_redirect'));
    }

    public function testTranslationPluginFallsBackToBasePageWhenTranslationMissing(): void
    {
        saveWikiText('unsupported', 'English notice', 'test');

        $stub = $this->makeTranslationStub('fr');
        $response = $this->request('id=wiki:syntax', self::INAPP, ['rules' => 'InAppBrowser unsupported'], '', $stub);

        $this->assertSame([wl('unsupported', '', true, '&')], $response->getData('send_redirect'));
    }

    public function testTranslationPluginFallsBackToCurrentPageLanguage(): void
    {
        saveWikiText('unsupported', 'English notice', 'test');
        saveWikiText('ja:unsupported', 'Japanese notice', 'test');

        $stub = $this->makeTranslationStub(false);
        $response = $this->request('id=ja:guide', self::INAPP, ['rules' => 'InAppBrowser unsupported'], '', $stub);

        $this->assertSame([wl('ja:unsupported', '', true, '&')], $response->getData('send_redirect'));
    }

    public function testTranslationPluginPreventsLoopAndAllowsLanguageSwitcher(): void
    {
        saveWikiText('unsupported', 'English notice', 'test');
        saveWikiText('zh:unsupported', 'Chinese notice', 'test');
        saveWikiText('ja:unsupported', 'Japanese notice', 'test');

        $stub = $this->makeTranslationStub('zh');
        $config = ['rules' => 'InAppBrowser unsupported'];

        // Already on zh:unsupported -> no redirect
        $onZh = $this->request('id=zh:unsupported', self::INAPP, $config, '', $stub);
        $this->assertSame([], $onZh->getData('send_redirect'));

        // Switched to ja:unsupported -> no bounce back to zh:unsupported
        $onJa = $this->request('id=ja:unsupported', self::INAPP, $config, '', $stub);
        $this->assertSame([], $onJa->getData('send_redirect'));

        // Switched to default-language unsupported -> no bounce back to zh:unsupported
        $onDefault = $this->request('id=unsupported', self::INAPP, $config, '', $stub);
        $this->assertSame([], $onDefault->getData('send_redirect'));
    }

    public function testTranslationPluginDoesNotDoublePrefixExplicitTargetsOrLangRules(): void
    {
        $stub = $this->makeTranslationStub('zh');

        // Target already in a language namespace
        $prefixedTarget = $this->request(
            'id=wiki:syntax',
            self::INAPP,
            ['rules' => 'InAppBrowser ja:unsupported'],
            '',
            $stub
        );
        $this->assertSame([wl('ja:unsupported', '', true, '&')], $prefixedTarget->getData('send_redirect'));

        // Rule with explicit lang: filter keeps its own target without auto-prefixing
        $explicitLang = $this->request(
            'id=wiki:syntax',
            self::INAPP,
            ['rules' => 'lang:zh InAppBrowser notice_cn'],
            'zh-CN',
            $stub
        );
        $this->assertSame([wl('notice_cn', '', true, '&')], $explicitLang->getData('send_redirect'));

        // use_translation = 0 disables translation integration
        $disabled = $this->request(
            'id=wiki:syntax',
            self::INAPP,
            ['rules' => 'InAppBrowser unsupported', 'use_translation' => 0],
            '',
            $stub
        );
        $this->assertSame([wl('unsupported', '', true, '&')], $disabled->getData('send_redirect'));
    }

    public function testMinimalTranslationHelperCompatibility(): void
    {
        // Only getBrowserLang() and buildTransID(), matching the minimal example API
        $minimal = new class {
            public function getBrowserLang(): string
            {
                return 'zh';
            }

            public function buildTransID(string $lc, string $page): array
            {
                return [':' . $lc . ':' . $page, $lc];
            }
        };

        $config = ['rules' => 'InAppBrowser unsupported'];

        $redirect = $this->request('id=wiki:syntax', self::INAPP, $config, '', $minimal);
        $this->assertSame([wl('zh:unsupported', '', true, '&')], $redirect->getData('send_redirect'));

        $noLoop = $this->request('id=zh:unsupported', self::INAPP, $config, '', $minimal);
        $this->assertSame([], $noLoop->getData('send_redirect'));
    }
}
