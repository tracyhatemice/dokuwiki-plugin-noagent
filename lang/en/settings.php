<?php

/**
 * English language file for the noagent plugin settings
 */

$lang['rules'] = 'Redirect rules, one per line. Format: <code>&lt;ua-regex&gt; &lt;target&gt;</code> or <code>lang:&lt;codes&gt; &lt;ua-regex&gt; &lt;target&gt;</code>. Lines starting with <code>#</code> are ignored. The User-Agent pattern is a case-insensitive regular expression without delimiters (escape <code>/</code> as <code>\/</code>). Target may be a DokuWiki page ID (optionally with <code>#section</code>) or an <code>http(s)://</code> URL.';
$lang['use_translation'] = 'When the Translation plugin is installed, automatically resolve internal target pages to the visitor\'s preferred language for rules without an explicit <code>lang:</code> filter.';
$lang['exclude_pages'] = 'Regular expression (case-insensitive, without delimiters, matched against <code>:page:id</code> like <code>hidepages</code>) for pages that should never trigger a redirect.';
$lang['skip_admin'] = 'Do not redirect logged-in administrators (also allows <code>?do=login</code> so administrators can sign in).';
