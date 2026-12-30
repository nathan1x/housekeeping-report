#!/bin/bash
# Installs the .plg the way Unraid's plugin script does (existing files are skipped), over older code, in a private namespace.
if [ "$1" != in ]; then exec unshare -mpf --mount-proc bash "$0" in "${PLG:-$(cd "$(dirname "$0")/.." && pwd)/housekeeping.report.plg}"; fi
cp "$2" /tmp/hk.plg; mkdir -p /boot /usr/local/emhttp; mount -t tmpfs b /boot; mount -t tmpfs e /usr/local/emhttp
D=/usr/local/emhttp/plugins/housekeeping.report; C=/boot/config/plugins/housekeeping.report; mkdir -p $D $C; F=0
ok() { if eval "$2"; then echo "ok   $1"; else echo "FAIL $1"; F=1; fi; }
echo '<?php echo "old";' | tee $D/engine.php >$D/gone.php; echo '["network:x"]' >$C/keep.json
cat >/tmp/inst.php <<'P'
<?php $x = simplexml_load_file($argv[1], null, LIBXML_NOCDATA);
foreach ($x->FILE as $f) { $a = $f->attributes(); if ((string)($a->Method ?: 'install') !== $argv[2]) continue; $n = (string)$a->Name;
  if ($n) { if (!file_exists(dirname($n))) mkdir(dirname($n), 0770, true); if (!file_exists($n)) file_put_contents($n, trim($f->INLINE) . PHP_EOL); chmod($n, octdec($a->Mode)); }
  elseif ($a->Run) { file_put_contents('/tmp/i.sh', $f->INLINE); passthru("$a->Run /tmp/i.sh", $rc); if ($rc) { echo "run failed $rc\n"; exit(1); } } }
P
v=$(sed -n 's/^<PLUGIN.*version="\([^"]*\)".*/\1/p' /tmp/hk.plg)
for i in "over old code" "over itself"; do php /tmp/inst.php /tmp/hk.plg install; ok "$i: the code that runs is $v" "[ \"\$(php $D/engine.php check | head -1 | cut -d, -f1)\" = 'Housekeeping Report $v' ]"; done
ok "old files are gone, the hook can run" "[ ! -e $D/gone.php ] && [ -x $D/event/started ]"
ok "every page and script is valid PHP" "for f in engine.php action.php HousekeepingReport.page; do php -l $D/\$f >/dev/null || exit 1; done"
ok "settings kept" "grep -q network:x $C/keep.json"
php /tmp/inst.php /tmp/hk.plg remove >/dev/null; ok "removal leaves nothing" "[ ! -e $D ] && [ ! -e $C ] && [ ! -e /var/run/housekeeping.report ]"
[ $F = 0 ] && echo "ALL OK"; exit $F
