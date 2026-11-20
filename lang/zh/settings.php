<?php

/**
 * Chinese language file for the noagent plugin settings
 */

$lang['rules'] = '重定向规则，每行一条。格式：<code>&lt;UA正则&gt; &lt;目标&gt;</code> 或 <code>lang:&lt;语言代码&gt; &lt;UA正则&gt; &lt;目标&gt;</code>。以 <code>#</code> 开头的行会被忽略。UA 正则不区分大小写且不含定界符（斜杠需转义为 <code>\/</code>）。目标可以是 DokuWiki 页面 ID（可附带 <code>#锚点</code>）或 <code>http(s)://</code> 外部链接。';
$lang['use_translation'] = '安装 Translation 插件时，对未显式指定 <code>lang:</code> 的规则自动按访客偏好语言解析站内目标页面。';
$lang['exclude_pages'] = '永不触发重定向的页面正则表达式（不区分大小写，不含定界符，与 <code>hidepages</code> 一样匹配 <code>:页面:ID</code>）。';
$lang['skip_admin'] = '不对已登录管理员执行重定向（同时放行 <code>?do=login</code> 以便管理员登录）。';
