#!/bin/bash
# Deploy of main (PHP + Blade + lang + config + routes + TS): no migration, so no maintenance mode.
# opcache.validate_timestamps=0 on production: optimize + reload php-fpm + queue:restart are what makes PHP changes live.
# The whole script stands in one block: bash reads a block to its end before it runs it, so the merge below may change
# this very file without the running deploy reading on in the new one.
{
set -u
cd /var/www/matplace-app || exit 1
git fetch -q origin
git status --short | grep -vE "__pycache__|result.json|:memory:.ses" | grep -q . && { echo "LOCAL CHANGES, stop"; exit 1; }
git merge-tree --write-tree HEAD origin/main >/dev/null || { echo "MERGE CONFLICT, stop"; exit 1; }
echo "server before: $(git log --oneline -1)"; echo "origin/main:   $(git log --oneline -1 origin/main)"
# the dump is kept compressed (17 Nov 2026: 36 plain dumps of 350 MB took 12 GB of a 75 GB disk; gzip makes a sixth of them)
# --single-transaction: the dump reads one moment of the database without locking its tables (all of them are InnoDB). The
# plain dump locked every table for its ten seconds and the pages asked for meanwhile waited for it (12 Dec 2026: the home
# page did not answer within 10 s right when the dump began)
TS=$(date +%Y%m%d-%H%M%S); cp .env /root/env-$TS.bak; ( set -o pipefail; mysqldump --single-transaction --quick matplace_app | gzip -6 > /root/matplace_app-$TS.sql.gz ) || { echo "DUMP FAILED, stop"; rm -f /root/matplace_app-$TS.sql.gz; exit 1; }
# retention (Roman 1 Nov 2026: old deploy dumps may go): the 5 newest dumps stay, whatever their age - ten deploys
# in one night left 71 dumps (4.6 GB) and the disk ran full on 23 Nov 2026
ls -1t /root/matplace_app-*.sql.gz /root/matplace_app-*.sql 2>/dev/null | tail -n +6 | xargs -r rm -f; find /root -maxdepth 1 -name 'env-*.bak' -mtime +60 -delete
echo "dumps kept: $(ls /root/matplace_app-*.sql* | wc -l), disk: $(df -h / | awk 'NR==2 {print $4" free, "$5}')"
git -c user.name="matplace deploy" -c user.email="deploy@matplace.com" merge -q --no-edit origin/main || { echo "MERGE FAILED"; git merge --abort; exit 1; }
composer install --no-dev -q -n || { echo "COMPOSER FAILED"; exit 1; }
# The front end is built beside the live one (public/build-next) and put in its place only when it is whole. A build straight
# into public/build emptied it first: for the seconds of the build the site had no manifest and a page asked for then
# answered with an error (12 Dec 2026, 13:12 "Vite manifest not found"). A failed build stops the deploy here, before the
# migration and the reload: the site goes on with the previous version, and the deploy is run again once the build is fixed.
rm -rf public/build-next
( set -o pipefail; npm ci --silent && MP_BUILD_DIR=build-next npm run build 2>&1 | tee /tmp/matplace-build.log | grep -E "error|built in|bundle ok" )
if [ $? -ne 0 ] || ! grep -q "bundle ok" /tmp/matplace-build.log || [ ! -s public/build-next/manifest.json ]; then
    echo "BUILD FAILED, stop: the site still runs the previous version (log: /tmp/matplace-build.log)"; tail -15 /tmp/matplace-build.log; rm -rf public/build-next; exit 1
fi
php artisan migrate --force 2>&1 | tail -3
# the new files first (their names carry a hash, nothing live is overwritten), then the manifest in one move; the files of
# earlier builds stay for two days, for the pages that were opened before the deploy and still ask for them
mkdir -p public/build/assets
cp -a public/build-next/assets/. public/build/assets/ && mv -f public/build-next/manifest.json public/build/manifest.json || { echo "SWAP OF THE BUILD FAILED, stop"; exit 1; }
rm -rf public/build-next
find public/build/assets -type f -mtime +1 -delete
php artisan view:clear -q; php artisan optimize -q
chown -R www-data:www-data storage bootstrap/cache public/build public/img
systemctl reload php8.2-fpm
php artisan queue:restart
echo "server after:  $(git log --oneline -1)"
for p in / /tools /models /model /en/ /es/ /farm /csp-report; do printf "%s %s\n" "$(curl -s -o /dev/null -w '%{http_code}' -X $([ "$p" = /csp-report ] && echo POST || echo GET) https://matplace.com$p)" "$p"; done
curl -s -I https://matplace.com/ | grep -i "content-security\|permissions-policy\|reporting-endpoints" | cut -c1-120
exit
}
