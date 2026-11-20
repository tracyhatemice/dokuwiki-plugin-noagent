#!/bin/bash
# HTTP checks against the `wiki` service, run as `docker compose run --rm smoke`.
set -uo pipefail

root="${WIKI_URL:-http://wiki}"
protected=/wiki/conf/local.protected.php

chrome='Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.0.0 Safari/537.36'
inapp='Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 InAppBrowser/2.1'
vivaldi='Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.0.0 Safari/537.36 Vivaldi/6.9.3447.54'
ie11='Mozilla/5.0 (Windows NT 10.0; WOW64; Trident/7.0; rv:11.0) like Gecko'

failed=0
response=$(mktemp)
headers=$(mktemp)
trap 'rm -f "$response" "$headers" "$protected"' EXIT

write_protected() {
    cat > "$protected"
}

matches() {
    if [ "${1:0:1}" = '!' ]; then
        ! cat "$headers" "$response" | grep -qiE "${1:1}"
    else
        cat "$headers" "$response" | grep -qiE "$1"
    fi
}

# expect <status> <user agent> <query> [<pattern>] [curl args...]
expect() {
    local status=$1 agent=$2 query=$3 pattern=${4:-} url got
    shift 4 2>/dev/null || shift $#
    url="$root/doku.php?$query"
    got=$(curl -gsS -o "$response" -D "$headers" -w '%{http_code}' -A "$agent" "$@" "$url")
    if [ "$got" != "$status" ]; then
        echo "FAIL $query (${agent%%/*}...): status $got, expected $status"
        failed=1
    elif [ -n "$pattern" ] && ! matches "$pattern"; then
        echo "FAIL $query (${agent%%/*}...): no match for /$pattern/"
        failed=1
    else
        echo "ok   $status $query${pattern:+  /$pattern/}"
    fi
}

echo "== default config (empty rules: no redirects)"
expect 200 "$chrome" 'id=start' 'noagent dev'
expect 200 "$inapp" 'id=start' 'noagent dev'
expect 200 "$vivaldi" 'id=start' 'noagent dev'

echo "== single rule (InAppBrowser -> unsupported)"
write_protected <<'EOF'
<?php
$conf['plugin']['noagent']['rules'] = 'InAppBrowser unsupported';
EOF

expect 200 "$chrome" 'id=start' 'noagent dev'
expect 302 "$inapp" 'id=start' '^Location: .*id=unsupported'
expect 302 "$inapp" 'id=does_not_exist' '^Location: .*id=unsupported'
expect 200 "$inapp" 'id=unsupported' 'Unsupported Browser'
rm -f "$protected"

echo "== multi-rule + language rules + exclude_pages"
write_protected <<'EOF'
<?php
$conf['plugin']['noagent']['rules'] = "lang:zh-tw,zh-hk InAppBrowser zh-tw:unsupported\nlang:zh InAppBrowser zh:unsupported\nInAppBrowser unsupported\nVivaldi wiki:vivaldi_notice\nMSIE|Trident\/7\.0 https://browsehappy.com/";
$conf['plugin']['noagent']['exclude_pages'] = '^:legal:';
EOF

expect 302 "$inapp" 'id=start' '^Location: .*id=zh:unsupported' -H 'Accept-Language: zh-CN,zh;q=0.9,en;q=0.8'
expect 302 "$inapp" 'id=start' '^Location: .*id=zh-tw:unsupported' -H 'Accept-Language: zh-TW,zh;q=0.9'
expect 302 "$inapp" 'id=start' '^Location: .*id=unsupported' -H 'Accept-Language: en-US,en;q=0.9'
expect 200 "$inapp" 'id=zh:unsupported' '不支持的浏览器' -H 'Accept-Language: zh-CN'
expect 302 "$vivaldi" 'id=start' '^Location: .*id=wiki:vivaldi_notice'
expect 200 "$vivaldi" 'id=wiki:vivaldi_notice' 'Vivaldi Notice'
expect 302 "$ie11" 'id=start' '^Location: https://browsehappy\.com/'
expect 200 "$inapp" 'id=legal:privacy' 'Privacy Policy'
rm -f "$protected"

echo "== skip_admin"
write_protected <<'EOF'
<?php
$conf['plugin']['noagent']['rules'] = 'InAppBrowser unsupported';
$conf['plugin']['noagent']['skip_admin'] = 1;
EOF

expect 200 "$inapp" 'id=start&do=login' 'id="dw__login"'
expect 200 "$inapp" 'id=start' 'noagent dev' -u admin:admin
rm -f "$protected"

echo "== admin lockout protection with skip_admin off"
write_protected <<'EOF'
<?php
$conf['plugin']['noagent']['rules'] = 'InAppBrowser unsupported';
EOF

expect 302 "$inapp" 'id=start' '^Location: .*id=unsupported' -u admin:admin
expect 200 "$inapp" 'id=start&do=admin' 'Administration' -u admin:admin

[ "$failed" = 0 ] && echo "all checks passed"
exit "$failed"
