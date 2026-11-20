<?php

namespace dokuwiki\plugin\noagent\test;

use dokuwiki\MailUtils;
use dokuwiki\plugin\config\core\ConfigParser;
use DokuWikiTest;

/**
 * General tests for the noagent plugin
 *
 * @group plugin_noagent
 * @group plugins
 */
class GeneralTest extends DokuWikiTest
{
    /**
     * Simple test to make sure plugin.info.txt is in the correct format
     */
    public function testPluginInfo(): void
    {
        $file = __DIR__ . '/../plugin.info.txt';
        $this->assertFileExists($file);

        $info = confToHash($file);

        $this->assertArrayHasKey('base', $info);
        $this->assertArrayHasKey('author', $info);
        $this->assertArrayHasKey('email', $info);
        $this->assertArrayHasKey('date', $info);
        $this->assertArrayHasKey('name', $info);
        $this->assertArrayHasKey('desc', $info);
        $this->assertArrayHasKey('url', $info);

        $this->assertEquals('noagent', $info['base']);
        $this->assertMatchesRegularExpression('/^https?:\/\//', $info['url']);
        $this->assertTrue(MailUtils::isValid($info['email']));
        $this->assertMatchesRegularExpression('/^\d\d\d\d-\d\d-\d\d$/', $info['date']);
        $this->assertTrue(false !== strtotime($info['date']));
    }

    /**
     * Ensure every conf['...'] entry in conf/default.php has a corresponding meta['...'] entry
     * in conf/metadata.php and vice versa.
     */
    public function testPluginConf(): void
    {
        $confFile = __DIR__ . '/../conf/default.php';
        $metaFile = __DIR__ . '/../conf/metadata.php';

        $this->assertFileExists($confFile);
        $this->assertFileExists($metaFile);

        $conf = [];
        $meta = [];
        include $confFile;
        include $metaFile;

        foreach ($conf as $key => $value) {
            $this->assertArrayHasKey(
                $key,
                $meta,
                'Key $meta[\'' . $key . '\'] missing in conf/metadata.php'
            );
        }

        foreach ($meta as $key => $value) {
            $this->assertArrayHasKey(
                $key,
                $conf,
                'Key $conf[\'' . $key . '\'] missing in conf/default.php'
            );
        }
    }

    /**
     * The configuration manager parses conf/default.php as text instead of including it, so it
     * has to produce the same defaults DokuWiki uses.
     */
    public function testPluginConfParsedLikeIncluded(): void
    {
        $conf = [];
        include __DIR__ . '/../conf/default.php';

        $this->assertEquals($conf, (new ConfigParser())->parse(__DIR__ . '/../conf/default.php'));
    }
}
