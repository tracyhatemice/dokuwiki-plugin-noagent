<?php

namespace dokuwiki\plugin\noagent\test;

use dokuwiki\plugin\noagent\RuleMatcher;
use DokuWikiTest;

/**
 * Unit tests for RuleMatcher
 *
 * @group plugin_noagent
 * @group plugins
 */
class RuleMatcherTest extends DokuWikiTest
{
    public function testParseRulesHandlesCommentsBlankLinesAndLangFilters(): void
    {
        $raw = implode("\r\n", [
            '# Leading comment',
            '',
            '   InAppBrowser   unsupported   ',
            'lang:zh-TW,zh_HK InAppBrowser zh-tw:unsupported',
            'lang:zh Linux; Android.*InAppBrowser zh:android_notice',
            'Vivaldi wiki:vivaldi#notice',
            'MSIE|Trident\/7\.0 https://browsehappy.com/',
            '   # Indented comment',
            'notenoughcolumns',
            '[unclosed-regex unsupported',
            'lang:!!! InAppBrowser invalid_lang',
            'unterminated/slash unsupported',
        ]);

        $rules = RuleMatcher::parseRules($raw);

        $this->assertSame([
            [
                'pattern' => 'InAppBrowser',
                'target' => 'unsupported',
                'langs' => [],
            ],
            [
                'pattern' => 'InAppBrowser',
                'target' => 'zh-tw:unsupported',
                'langs' => ['zh-tw', 'zh-hk'],
            ],
            [
                'pattern' => 'Linux; Android.*InAppBrowser',
                'target' => 'zh:android_notice',
                'langs' => ['zh'],
            ],
            [
                'pattern' => 'Vivaldi',
                'target' => 'wiki:vivaldi#notice',
                'langs' => [],
            ],
            [
                'pattern' => 'MSIE|Trident\/7\.0',
                'target' => 'https://browsehappy.com/',
                'langs' => [],
            ],
        ], $rules);
    }

    public function testParseAcceptLanguage(): void
    {
        $langs = RuleMatcher::parseAcceptLanguage('en-US;q=0.7, zh_CN, zh;q=0.9, de;q=0, *;q=0.1, fr;q=0.9, ja;q=1.5');

        $this->assertSame([
            'zh-cn' => 1.0,
            'zh' => 0.9,
            'fr' => 0.9,
            'en-us' => 0.7,
        ], $langs);
    }

    public function testParseAcceptLanguageEmptyAndDuplicates(): void
    {
        $this->assertSame([], RuleMatcher::parseAcceptLanguage(''));
        $this->assertSame([], RuleMatcher::parseAcceptLanguage('   '));
        $this->assertSame(
            ['en' => 0.8],
            RuleMatcher::parseAcceptLanguage('en;q=0.8, EN;q=0.2')
        );
    }

    public function testMatchBasicUserAgents(): void
    {
        $rules = RuleMatcher::parseRules(
            "InAppBrowser unsupported\n"
            . "Vivaldi vivaldi_notice\n"
        );

        $inApp = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 '
            . '(KHTML, like Gecko) Mobile/15E148 InAppBrowser/2.1';
        $vivaldi = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) '
            . 'Chrome/129.0.0.0 Safari/537.36 Vivaldi/6.9.3447.54';
        $chrome = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) '
            . 'Chrome/129.0.0.0 Safari/537.36';

        $this->assertSame('unsupported', RuleMatcher::match($rules, $inApp)['target']);
        $this->assertSame('vivaldi_notice', RuleMatcher::match($rules, $vivaldi)['target']);
        $this->assertNull(RuleMatcher::match($rules, $chrome));
        $this->assertNull(RuleMatcher::match($rules, ''));
    }

    public function testMatchPrefersHigherVisitorLanguageQualityOverRuleOrder(): void
    {
        $rules = RuleMatcher::parseRules(
            "lang:en InAppBrowser en:unsupported\n"
            . "lang:zh InAppBrowser zh:unsupported\n"
            . "InAppBrowser unsupported\n"
        );

        $ua = 'Mozilla/5.0 InAppBrowser/2.1';

        // Visitor prefers zh-CN (q=1.0) over en-US (q=0.8) -> zh rule wins even though en rule is listed first
        $zhFirst = RuleMatcher::parseAcceptLanguage('zh-CN,zh;q=0.9,en-US;q=0.8');
        $this->assertSame('zh:unsupported', RuleMatcher::match($rules, $ua, $zhFirst)['target']);

        // Visitor prefers fr (no rule), then en-US (q=0.8) -> en rule wins
        $frThenEn = RuleMatcher::parseAcceptLanguage('fr-FR,fr;q=0.9,en-US;q=0.8');
        $this->assertSame('en:unsupported', RuleMatcher::match($rules, $ua, $frThenEn)['target']);

        // Visitor prefers ja (no lang rule) -> unconditional fallback wins
        $jaOnly = RuleMatcher::parseAcceptLanguage('ja-JP,ja;q=0.9');
        $this->assertSame('unsupported', RuleMatcher::match($rules, $ua, $jaOnly)['target']);
    }

    public function testMatchPrefersMoreSpecificLanguageTagAtEqualQuality(): void
    {
        $rules = RuleMatcher::parseRules(
            "lang:zh InAppBrowser zh:unsupported\n"
            . "lang:zh-hans InAppBrowser zh-hans:unsupported\n"
            . "lang:zh-tw InAppBrowser zh-tw:unsupported\n"
        );

        $ua = 'InAppBrowser/2.1';

        $tw = RuleMatcher::parseAcceptLanguage('zh-TW,zh;q=0.9');
        $this->assertSame('zh-tw:unsupported', RuleMatcher::match($rules, $ua, $tw)['target']);

        $hansCn = RuleMatcher::parseAcceptLanguage('zh-Hans-CN,zh;q=0.9');
        $this->assertSame('zh-hans:unsupported', RuleMatcher::match($rules, $ua, $hansCn)['target']);

        $cn = RuleMatcher::parseAcceptLanguage('zh-CN,zh;q=0.9');
        $this->assertSame('zh:unsupported', RuleMatcher::match($rules, $ua, $cn)['target']);
    }

    public function testUnconditionalRuleBeforeLangBlockTakesPrecedence(): void
    {
        $rules = RuleMatcher::parseRules(
            "Windows.*InAppBrowser desktop_notice\n"
            . "lang:zh InAppBrowser zh:mobile_notice\n"
            . "InAppBrowser mobile_notice\n"
        );

        $zh = RuleMatcher::parseAcceptLanguage('zh-CN');

        $desktop = 'Mozilla/5.0 (Windows NT 10.0) InAppBrowser/3.9 Desktop';
        $mobile = 'Mozilla/5.0 (Linux; Android 14) InAppBrowser/2.1';

        $this->assertSame('desktop_notice', RuleMatcher::match($rules, $desktop, $zh)['target']);
        $this->assertSame('zh:mobile_notice', RuleMatcher::match($rules, $mobile, $zh)['target']);
    }
}
