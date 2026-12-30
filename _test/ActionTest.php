<?php

namespace dokuwiki\plugin\noagent\test;

use action_plugin_noagent;
use dokuwiki\Extension\Event;
use dokuwiki\Extension\EventHandler;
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

    /** @var array<string, mixed> */
    private array $savedServer = [];
    /** @var mixed */
    private $savedId;
    /** @var mixed */
    private $savedAct;
    /** @var mixed */
    private $savedUserinfo;
    /** @var mixed */
    private $savedAuthAcl;

    public function setUp(): void
    {
        global $ID, $ACT, $USERINFO, $AUTH_ACL;
        parent::setUp();
        $this->savedServer = $_SERVER;
        $this->savedId = $ID;
        $this->savedAct = $ACT;
        $this->savedUserinfo = $USERINFO;
        $this->savedAuthAcl = $AUTH_ACL;
    }

    public function tearDown(): void
    {
        global $ID, $ACT, $USERINFO, $AUTH_ACL;
        $_SERVER = $this->savedServer;
        $ID = $this->savedId;
        $ACT = $this->savedAct;
        $USERINFO = $this->savedUserinfo;
        $AUTH_ACL = $this->savedAuthAcl;
        parent::tearDown();
    }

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
        $request->setServer('HTTP_ACCEPT_LANGUAGE', $acceptLang);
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
        $response = $this->request(
            'id=wiki:syntax',
            self::INAPP,
            ['rules' => 'InAppBrowser unsupported'],
            'zh-CN',
            $stub
        );

        $this->assertSame([wl('zh:unsupported', '', true, '&')], $response->getData('send_redirect'));
    }

    public function testTranslationPluginFallsBackToBasePageWhenTranslationMissing(): void
    {
        saveWikiText('unsupported', 'English notice', 'test');

        $stub = $this->makeTranslationStub('fr');
        $response = $this->request(
            'id=wiki:syntax',
            self::INAPP,
            ['rules' => 'InAppBrowser unsupported'],
            'fr-FR',
            $stub
        );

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
        $onZh = $this->request('id=zh:unsupported', self::INAPP, $config, 'zh-CN', $stub);
        $this->assertSame([], $onZh->getData('send_redirect'));

        // Switched to ja:unsupported -> no bounce back to zh:unsupported
        $onJa = $this->request('id=ja:unsupported', self::INAPP, $config, 'zh-CN', $stub);
        $this->assertSame([], $onJa->getData('send_redirect'));

        // Switched to default-language unsupported -> no bounce back to zh:unsupported
        $onDefault = $this->request('id=unsupported', self::INAPP, $config, 'zh-CN', $stub);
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
            'zh-CN',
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
            'zh-CN',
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

        $redirect = $this->request('id=wiki:syntax', self::INAPP, $config, 'zh-CN', $minimal);
        $this->assertSame([wl('zh:unsupported', '', true, '&')], $redirect->getData('send_redirect'));

        $noLoop = $this->request('id=zh:unsupported', self::INAPP, $config, 'zh-CN', $minimal);
        $this->assertSame([], $noLoop->getData('send_redirect'));
    }

    public function testMissingAcceptLanguageDoesNotCallGetBrowserLang(): void
    {
        saveWikiText('unsupported', 'English notice', 'test');
        saveWikiText('ja:unsupported', 'Japanese notice', 'test');

        $guardStub = new class {
            public int $browserLangCalls = 0;

            public function getBrowserLang(): string
            {
                $this->browserLangCalls++;
                throw new \RuntimeException('getBrowserLang must not be called when HTTP_ACCEPT_LANGUAGE is empty');
            }

            public function getLangPart(string $id): string
            {
                return $this->getTransParts($id)[0];
            }

            public function getTransParts(string $id): array
            {
                $parts = explode(':', $id, 2);
                if (count($parts) === 2 && in_array($parts[0], ['zh', 'ja'], true)) {
                    return [$parts[0], $parts[1]];
                }
                return ['', $id];
            }

            public function buildTransID(string $lng, string $idpart): array
            {
                if ($lng === '') {
                    return [':' . $idpart, ''];
                }
                return [':' . $lng . ':' . $idpart, $lng];
            }
        };

        $fromJa = $this->request('id=ja:guide', self::INAPP, ['rules' => 'InAppBrowser unsupported'], '', $guardStub);
        $this->assertSame([wl('ja:unsupported', '', true, '&')], $fromJa->getData('send_redirect'));
        $this->assertSame(0, $guardStub->browserLangCalls);

        $fromRoot = $this->request(
            'id=wiki:syntax',
            self::INAPP,
            ['rules' => 'InAppBrowser unsupported'],
            '',
            $guardStub
        );
        $this->assertSame([wl('unsupported', '', true, '&')], $fromRoot->getData('send_redirect'));
        $this->assertSame(0, $guardStub->browserLangCalls);

        // Whitespace-only Accept-Language must also skip getBrowserLang()
        $whitespaceHeader = $this->request(
            'id=ja:guide',
            self::INAPP,
            ['rules' => 'InAppBrowser unsupported'],
            "   \t  ",
            $guardStub
        );
        $this->assertSame([wl('ja:unsupported', '', true, '&')], $whitespaceHeader->getData('send_redirect'));
        $this->assertSame(0, $guardStub->browserLangCalls);
    }

    public function testNormalBrowserDoesNotQueryTranslationHelper(): void
    {
        $spy = new class {
            public int $calls = 0;

            public function getBrowserLang(): string
            {
                $this->calls++;
                return 'zh';
            }

            public function getLangPart(string $id): string
            {
                $this->calls++;
                return 'zh';
            }

            public function getTransParts(string $id): array
            {
                $this->calls++;
                return ['', $id];
            }

            public function buildTransID(string $lng, string $idpart): array
            {
                $this->calls++;
                return [':' . $lng . ':' . $idpart, $lng];
            }
        };

        $config = [
            'rules' => "lang:zh InAppBrowser zh:unsupported\nInAppBrowser unsupported",
            'use_translation' => 1,
        ];

        $chrome = $this->request('id=wiki:syntax', self::CHROME, $config, '', $spy);
        $this->assertSame([], $chrome->getData('send_redirect'));
        $this->assertSame(0, $spy->calls);
    }

    public function testRedirectEmitsNoStoreAndMergedVaryHeaders(): void
    {
        global $conf, $ID, $ACT, $INPUT;

        $plugin = new class extends action_plugin_noagent {
            /** @var string[] */
            public array $sentHeaders = [];
            /** @var string[] */
            public array $existingHeaders = [];
            public ?int $sentStatus = null;
            public ?string $redirectedTo = null;

            public function getPluginName()
            {
                return 'noagent';
            }

            protected function sendHeader(string $header, bool $replace = true): void
            {
                $this->sentHeaders[] = $header;
            }

            protected function sendStatus(int $status): void
            {
                $this->sentStatus = $status;
            }

            protected function redirect(string $url): void
            {
                $this->redirectedTo = $url;
            }

            protected function getSentHeaders(): array
            {
                return $this->existingHeaders;
            }
        };

        $ID = 'wiki:syntax';
        $ACT = 'show';
        $INPUT->server->set('HTTP_USER_AGENT', self::INAPP);
        $INPUT->server->set('HTTP_ACCEPT_LANGUAGE', '');

        // Case 1: use_translation=1 merges User-Agent and Accept-Language into existing Vary
        $conf['plugin']['noagent'] = ['rules' => 'InAppBrowser unsupported', 'use_translation' => 1];
        $plugin->loadConfig();
        $plugin->setTranslationHelper(null);
        $plugin->existingHeaders = ['Vary: Accept-Encoding'];
        $plugin->sentHeaders = [];
        $plugin->sentStatus = null;
        $plugin->redirectedTo = null;

        $act = 'show';
        $event = new Event('ACTION_ACT_PREPROCESS', $act);
        $plugin->handleRedirect($event, null);

        $this->assertSame(302, $plugin->sentStatus);
        $this->assertSame(wl('unsupported', '', true, '&'), $plugin->redirectedTo);
        $this->assertContains('Cache-Control: private, no-store', $plugin->sentHeaders);
        $this->assertContains('Pragma: no-cache', $plugin->sentHeaders);
        $this->assertContains('Vary: Accept-Encoding, User-Agent, Accept-Language', $plugin->sentHeaders);
        $this->assertFalse($event->mayRunDefault());
        $this->assertFalse($event->mayPropagate());

        // Case 2: use_translation=0 and unconditional rule -> Vary only adds User-Agent
        $conf['plugin']['noagent'] = ['rules' => 'InAppBrowser unsupported', 'use_translation' => 0];
        $plugin->loadConfig();
        $plugin->existingHeaders = ['Vary: Accept-Encoding'];
        $plugin->sentHeaders = [];

        $event2 = new Event('ACTION_ACT_PREPROCESS', $act);
        $plugin->handleRedirect($event2, null);

        $this->assertContains('Vary: Accept-Encoding, User-Agent', $plugin->sentHeaders);
        $this->assertNotContains('Vary: Accept-Encoding, User-Agent, Accept-Language', $plugin->sentHeaders);

        // Case 3: Existing Vary: * is preserved without appending tokens
        $plugin->existingHeaders = ['Vary: *'];
        $plugin->sentHeaders = [];

        $event3 = new Event('ACTION_ACT_PREPROCESS', $act);
        $plugin->handleRedirect($event3, null);

        $this->assertContains('Vary: *', $plugin->sentHeaders);
    }

    public function testActionHeadersSendMergesVaryOnlyWhenRulesConfigured(): void
    {
        global $conf;

        /** @var action_plugin_noagent $plugin */
        $plugin = plugin_load('action', 'noagent');

        // Empty rules -> no Vary added
        $conf['plugin']['noagent'] = ['rules' => '', 'use_translation' => 1];
        $plugin->loadConfig();
        $headers = ['Content-Type: text/html; charset=utf-8'];
        $plugin->handleHeadersSend(new Event('ACTION_HEADERS_SEND', $headers), null);
        $this->assertSame(['Content-Type: text/html; charset=utf-8'], $headers);

        // Unconditional rule + use_translation=0 -> merges User-Agent without duplicates
        $conf['plugin']['noagent'] = ['rules' => 'InAppBrowser unsupported', 'use_translation' => 0];
        $plugin->loadConfig();
        $headers = ['Content-Type: text/html; charset=utf-8', 'Vary: Accept-Encoding'];
        $plugin->handleHeadersSend(new Event('ACTION_HEADERS_SEND', $headers), null);
        $plugin->handleHeadersSend(new Event('ACTION_HEADERS_SEND', $headers), null);
        $this->assertSame(
            ['Content-Type: text/html; charset=utf-8', 'Vary: Accept-Encoding, User-Agent'],
            $headers
        );

        // Language-filtered rule -> adds User-Agent and Accept-Language
        $conf['plugin']['noagent'] = ['rules' => 'lang:zh InAppBrowser zh:unsupported', 'use_translation' => 0];
        $plugin->loadConfig();
        $headers = ['Content-Type: text/html; charset=utf-8'];
        $plugin->handleHeadersSend(new Event('ACTION_HEADERS_SEND', $headers), null);
        $this->assertSame(
            ['Content-Type: text/html; charset=utf-8', 'Vary: User-Agent, Accept-Language'],
            $headers
        );

        // Vary: * (even alongside other tokens) is preserved intact
        $headers = ['Content-Type: text/html; charset=utf-8', 'Vary: Accept-Encoding, *'];
        $plugin->handleHeadersSend(new Event('ACTION_HEADERS_SEND', $headers), null);
        $this->assertSame(['Content-Type: text/html; charset=utf-8', 'Vary: *'], $headers);

        // Multiple existing Vary headers and case-insensitive duplicates collapse cleanly
        $conf['plugin']['noagent'] = ['rules' => 'InAppBrowser unsupported', 'use_translation' => 0];
        $plugin->loadConfig();
        $headers = ['Content-Type: text/html; charset=utf-8', 'Vary: Accept-Encoding', 'Vary: user-agent'];
        $plugin->handleHeadersSend(new Event('ACTION_HEADERS_SEND', $headers), null);
        $this->assertSame(
            ['Content-Type: text/html; charset=utf-8', 'Vary: Accept-Encoding, user-agent'],
            $headers
        );
    }

    public function testActionExportPostprocessMergesVaryOnlyWhenRulesConfigured(): void
    {
        global $conf;

        /** @var action_plugin_noagent $plugin */
        $plugin = plugin_load('action', 'noagent');

        // Empty rules -> export headers unchanged
        $conf['plugin']['noagent'] = ['rules' => '', 'use_translation' => 1];
        $plugin->loadConfig();
        $data = ['headers' => ['Content-Type' => 'text/plain']];
        $plugin->handleExportPostprocess(new Event('ACTION_EXPORT_POSTPROCESS', $data), null);
        $this->assertSame(['Content-Type' => 'text/plain'], $data['headers']);

        // Unconditional rule + use_translation=0 -> merges User-Agent into existing Vary key case-insensitively
        $conf['plugin']['noagent'] = ['rules' => 'InAppBrowser unsupported', 'use_translation' => 0];
        $plugin->loadConfig();
        $data = ['headers' => ['Content-Type' => 'text/plain', 'vary' => 'Accept-Encoding']];
        $plugin->handleExportPostprocess(new Event('ACTION_EXPORT_POSTPROCESS', $data), null);
        $this->assertSame(
            ['Content-Type' => 'text/plain', 'Vary' => 'Accept-Encoding, User-Agent'],
            $data['headers']
        );

        // Language-filtered rule -> sets Vary: User-Agent, Accept-Language
        $conf['plugin']['noagent'] = ['rules' => 'lang:zh InAppBrowser zh:unsupported', 'use_translation' => 0];
        $plugin->loadConfig();
        $data = ['headers' => ['Content-Type' => 'text/html']];
        $plugin->handleExportPostprocess(new Event('ACTION_EXPORT_POSTPROCESS', $data), null);
        $this->assertSame(
            ['Content-Type' => 'text/html', 'Vary' => 'User-Agent, Accept-Language'],
            $data['headers']
        );

        // Existing Vary: * is preserved intact
        $data = ['headers' => ['Content-Type' => 'text/html', 'Vary' => '*']];
        $plugin->handleExportPostprocess(new Event('ACTION_EXPORT_POSTPROCESS', $data), null);
        $this->assertSame(['Content-Type' => 'text/html', 'Vary' => '*'], $data['headers']);
    }

    public function testHookRunsOnActionActPreprocessAfterDefaultSequenceHooks(): void
    {
        global $conf, $ID, $ACT, $INPUT;

        $conf['plugin']['noagent'] = ['rules' => 'InAppBrowser unsupported'];
        $ID = 'wiki:syntax';
        $ACT = 'show';
        $INPUT->server->set('HTTP_USER_AGENT', self::INAPP);

        $plugin = new class extends action_plugin_noagent {
            public bool $redirected = false;

            public function getPluginName()
            {
                return 'noagent';
            }

            protected function sendHeader(string $header, bool $replace = true): void
            {
            }

            protected function sendStatus(int $status): void
            {
            }

            protected function redirect(string $url): void
            {
                $this->redirected = true;
            }

            protected function getSentHeaders(): array
            {
                return [];
            }
        };
        $plugin->loadConfig();

        $controller = new class extends EventHandler {
            public function __construct()
            {
            }
        };

        // Register noagent FIRST (mimicking alphabetical order 'noagent' < 'robot404')
        $plugin->register($controller);

        $this->assertFalse($controller->hasHandlerForEvent('DOKUWIKI_STARTED', 'BEFORE'));
        $this->assertTrue($controller->hasHandlerForEvent('ACTION_ACT_PREPROCESS', 'BEFORE'));
        $this->assertTrue($controller->hasHandlerForEvent('ACTION_HEADERS_SEND', 'BEFORE'));
        $this->assertTrue($controller->hasHandlerForEvent('ACTION_EXPORT_POSTPROCESS', 'BEFORE'));

        // Register a default seq=0 hook AFTER noagent that stops propagation
        $order = [];
        $stop = true;
        $controller->register_hook(
            'ACTION_ACT_PREPROCESS',
            'BEFORE',
            null,
            static function (Event $event) use (&$order, &$stop): void {
                $order[] = 'seq0';
                if ($stop) {
                    $event->stopPropagation();
                }
            }
        );

        $act = 'show';
        $event = new Event('ACTION_ACT_PREPROCESS', $act);
        $controller->process_event($event, 'BEFORE');

        $this->assertSame(['seq0'], $order);
        $this->assertFalse($plugin->redirected);

        // When seq=0 hook lets propagation continue, noagent redirects after it
        $stop = false;
        $order = [];
        $event2 = new Event('ACTION_ACT_PREPROCESS', $act);
        $controller->process_event($event2, 'BEFORE');

        $this->assertSame(['seq0'], $order);
        $this->assertTrue($plugin->redirected);
    }

    public function testLogoutActionIsNeverRedirected(): void
    {
        global $USERINFO, $conf, $ID, $INPUT;

        $USERINFO = ['grps' => ['user']];
        $conf['plugin']['noagent'] = ['rules' => 'InAppBrowser unsupported', 'skip_admin' => 0];
        $ID = 'wiki:syntax';
        $INPUT->server->set('HTTP_USER_AGENT', self::INAPP);
        $INPUT->server->set('REMOTE_USER', 'alice');

        /** @var action_plugin_noagent $plugin */
        $plugin = plugin_load('action', 'noagent');
        $plugin->loadConfig();
        $this->assertNull($plugin->resolveRedirectUrl('logout'));

        $response = $this->request(
            'id=wiki:syntax&do=logout&sectok=' . getSecurityToken(),
            self::INAPP,
            ['rules' => 'InAppBrowser unsupported', 'skip_admin' => 0],
            '',
            null,
            ['REMOTE_USER' => 'alice']
        );

        // Logout::preProcess() executes and redirects to ?do=login instead of noagent blocking logout
        $redirects = $response->getData('send_redirect');
        $this->assertNotEmpty($redirects);
        $this->assertSame(wl('wiki:syntax', ['do' => 'login'], true, '&'), $redirects[0]);
    }

    public function testTranslateTargetPageFallsBackWhenTranslationIsAclDeniedOrHidden(): void
    {
        global $conf, $AUTH_ACL, $USERINFO;

        saveWikiText('unsupported', 'English notice', 'test');
        saveWikiText('zh:unsupported', 'Chinese notice', 'test');

        $stub = $this->makeTranslationStub('zh');
        $USERINFO = null;

        // Deny zh:* via ACL while allowing *
        $conf['useacl'] = 1;
        $AUTH_ACL = [
            "*\t@ALL\t1\n",
            "zh:*\t@ALL\t0\n",
        ];

        $aclDenied = $this->request(
            'id=wiki:syntax',
            self::INAPP,
            ['rules' => 'InAppBrowser unsupported'],
            'zh-CN',
            $stub
        );
        $this->assertSame([wl('unsupported', '', true, '&')], $aclDenied->getData('send_redirect'));

        // Allow zh:* via ACL, but hide zh: namespace via hidepages (matched against ':' . $id)
        $AUTH_ACL = [
            "*\t@ALL\t1\n",
        ];
        $conf['hidepages'] = '^:zh:';

        $hidden = $this->request(
            'id=wiki:syntax',
            self::INAPP,
            ['rules' => 'InAppBrowser unsupported'],
            'zh-CN',
            $stub
        );
        $this->assertSame([wl('unsupported', '', true, '&')], $hidden->getData('send_redirect'));

        // When zh:* is both ACL-readable and visible, redirect resolves to zh:unsupported
        $conf['hidepages'] = '';
        $allowed = $this->request(
            'id=wiki:syntax',
            self::INAPP,
            ['rules' => 'InAppBrowser unsupported'],
            'zh-CN',
            $stub
        );
        $this->assertSame([wl('zh:unsupported', '', true, '&')], $allowed->getData('send_redirect'));
    }

    public function testInvalidExternalUrlTargetIsIgnored(): void
    {
        $config = [
            'rules' => implode("\n", [
                'EmptyHost https://',
                'SlashHost https:///evil',
                "ControlChar https://example.com/\x07bad",
            ]),
        ];

        $emptyHost = $this->request('id=wiki:syntax', 'EmptyHost/1.0', $config);
        $this->assertSame([], $emptyHost->getData('send_redirect'));

        $slashHost = $this->request('id=wiki:syntax', 'SlashHost/1.0', $config);
        $this->assertSame([], $slashHost->getData('send_redirect'));

        $controlChar = $this->request('id=wiki:syntax', 'ControlChar/1.0', $config);
        $this->assertSame([], $controlChar->getData('send_redirect'));
    }
}
