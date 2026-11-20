#!/bin/bash
# Entry point of the `wiki` service: a throwaway DokuWiki with fixtures for
# every case the plugin handles, served by Apache on port 80.
set -euo pipefail

wiki=/var/www/html
export DOKUWIKI_DIR=$wiki
bash "$wiki/lib/plugins/noagent/docker/seed-dokuwiki.sh" true

cat > "$wiki/conf/local.php" <<'EOC'
<?php
$conf['title'] = 'noagent dev';
$conf['lang'] = 'en';
$conf['license'] = 'cc-by-sa';
$conf['useacl'] = 1;
$conf['superuser'] = '@admin';
$conf['send404'] = 1;
EOC

# password is "admin"; this wiki is a throwaway dev container on loopback
printf 'admin:%s:Admin:admin@example.com:admin,user\n' \
    "$(php -r 'echo password_hash("admin", PASSWORD_DEFAULT);')" \
    > "$wiki/conf/users.auth.php"

cat > "$wiki/conf/acl.auth.php" <<'EOA'
*   @ALL   1
*   @user  8
EOA

mkdir -p "$wiki/data/pages/zh" "$wiki/data/pages/zh-tw" "$wiki/data/pages/wiki" "$wiki/data/pages/legal"
echo '====== noagent dev ======' > "$wiki/data/pages/start.txt"
echo '====== Unsupported Browser ======' > "$wiki/data/pages/unsupported.txt"
echo '====== 不支持的浏览器 ======' > "$wiki/data/pages/zh/unsupported.txt"
echo '====== 不支援的瀏覽器 ======' > "$wiki/data/pages/zh-tw/unsupported.txt"
echo '====== Vivaldi Notice ======' > "$wiki/data/pages/wiki/vivaldi_notice.txt"
echo '====== Privacy Policy ======' > "$wiki/data/pages/legal/privacy.txt"

chown -R www-data:www-data "$wiki/conf" "$wiki/data"

exec apache2-foreground
