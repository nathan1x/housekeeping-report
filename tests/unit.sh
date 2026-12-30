#!/bin/bash
# Runs the checks against a real Docker and stand-ins for Unraid's files, in a private mount namespace. Needs root, docker, php and unshare.
# It makes Docker objects named hktest-*, and removes them. Everything Unraid-side (/boot, /mnt, /etc/cron.d) is only seen inside the namespace.
H=$(cd "$(dirname "$0")/.." && pwd); IMG=${IMG:-alpine:3.19}
clean() { docker rm -f hktest-run hktest-stopped; docker network rm hktest-used hktest-old hktest-stack; docker volume rm hktest-used hktest-stopped hktest-old "$(cat /tmp/hktest-anon)"; docker image rm hktest:used hktest:old hktest:old2; } >/dev/null 2>&1
if [ "$1" != in ]; then
    clean; docker image inspect "$IMG" >/dev/null 2>&1 || docker pull -q "$IMG" || exit 1
    for n in used old; do docker network create hktest-$n; done >/dev/null; docker network create --label com.docker.compose.project=blog hktest-stack >/dev/null
    for v in used stopped old; do docker volume create hktest-$v; done >/dev/null; docker volume create >/tmp/hktest-anon
    for i in used old; do echo "FROM $IMG
LABEL hk=$i
RUN echo $i >/f" | docker build -q -t hktest:$i - >/dev/null; done; docker tag hktest:old hktest:old2
    docker run -d --name hktest-run --network hktest-used -v hktest-used:/v -v /mnt/hktestpool/appdata/webapp/conf:/c -v /mnt/hktestpool:/all "$IMG" sleep 600 >/dev/null || exit 1
    docker create --name hktest-stopped -v hktest-stopped:/v -v /mnt/user/appdata/paused:/c hktest:used >/dev/null
    unshare -m bash "$0" in "$H"; rc=$?; clean; rmdir -p /mnt/hktestpool/appdata/webapp/conf 2>/dev/null; rmdir /mnt/user/appdata/paused /mnt/user/appdata /mnt/user 2>/dev/null; exit $rc
fi
H=$2; F=0
for d in /boot /mnt /etc/cron.d /var/local /usr/local/emhttp /var/run/housekeeping.report /usr/local/sbin; do mkdir -p $d; mount -t tmpfs t $d; done
ok() { if eval "$2"; then echo "ok   $1"; else echo "FAIL $1"; F=1; fi; }
P=/usr/local/emhttp/plugins/housekeeping.report; C=/boot/config/plugins; mkdir -p $P; cp "$H"/src/* $P/
mkdir -p /boot/config/shares $C/{user.scripts/scripts/{Nightly\ Copy,sensor},dockerMan/templates-user,housekeeping.report,some.tool,appdata.backup} /var/local/emhttp /usr/local/emhttp/webGui/scripts /tmp/hkbin
echo 'mdState="STARTED"' >/var/local/emhttp/var.ini; printf '["media"]\nname="media"\n["Photos"]\nname="Photos"\n' >/var/local/emhttp/shares.ini
for s in media photos oldgames; do echo 'shareComment="ROM files"' >/boot/config/shares/$s.cfg; done
printf 'DOCKER_ENABLED="yes"\nDOCKER_APP_CONFIG_PATH="/mnt/fast/appdata/"\nDOCKER_IMAGE_FILE="/mnt/fast/appdata/docker.img"\n' >/boot/config/docker.cfg
printf 'SERVICE="enable"\nDOMAINDIR="/mnt/fast/domains/"\n' >/boot/config/domain.cfg
mkdir -p /mnt/fast/appdata/{webapp,paused,sensortool,plugintool,oldapp,toolplug,"old app 2",sensor,.hidden,12} /mnt/fast/domains/{Lab,Renamed,OldBox}; touch /mnt/fast/appdata/docker.img; ln -s /mnt/fast /mnt/link
echo '<Container><Name>oldapp</Name><Config Name="c" Type="Path">/mnt/user/appdata/oldapp</Config></Container>' >$C/dockerMan/templates-user/my-oldapp.xml
echo 'x=$(/mnt/user/appdata/sensortool/bin show)' >$C/user.scripts/scripts/sensor/script; echo '#' >"$C/user.scripts/scripts/Nightly Copy/script"
touch $C/ToolPlug.plg; echo 'TOOL="/mnt/fast/appdata/plugintool"' >$C/some.tool/some.tool.cfg; echo 'L="/mnt/fast/appdata/oldapp"' >$C/appdata.backup/x.cfg
echo '{"a":{"script":"/boot/config/plugins/user.scripts/scripts/Weekly Gone/script","frequency":"weekly"},"b":{"script":"/boot/config/plugins/user.scripts/scripts/Off Gone/script","frequency":"disabled"}}' >$C/user.scripts/schedule.json
cat >/etc/cron.d/root <<X
# comment /not/here
*/1 * * * * /usr/bin/env true &> /dev/null
0 16 * * 4 /usr/local/emhttp/plugins/user.scripts/startCustom.php /boot/config/plugins/user.scripts/scripts/Nightly Copy/script > /dev/null 2>&1
5 16 * * 4 /usr/local/emhttp/plugins/user.scripts/startCustom.php /boot/config/plugins/user.scripts/scripts/Nightly Copy Old/script > /dev/null 2>&1
0 3 * * 0 [[ \$(date +%e) -le 7 ]] && /bin/true check NOCORRECT &> /dev/null || :
0 4 * * * /usr/bin/php -q /usr/local/emhttp/plugins/gone/run.php now >/dev/null 2>&1
0 5 * * * [ -x /opt/maybe ] && /opt/maybe
0 6 * * * cd /tmp && nice -n 19 /opt/missing --out=/nowhere/x
@daily /mnt/disks/usb/copy.sh
X
mkdir -p /usr/local/emhttp/plugins/user.scripts; touch /usr/local/emhttp/plugins/user.scripts/startCustom.php
cat >/tmp/hkbin/virsh <<'X'
#!/bin/bash
[ -z "$VIRSH_FAIL" ] || exit 1
case $1 in list) printf 'lab\nServer Two\n\n';; dumpxml) [ "$2" = lab ] && echo "<domain/>" || echo "<source file='/mnt/user/domains/Renamed/vdisk1.img'/>";; esac
X
printf '#!/bin/bash\nprintf "fast/domains/OldBox\\t96K\\t/mnt/fast/domains/OldBox\\nfast/domains/Asleep\\t3G\\t/mnt/fast/domains/Asleep\\nfast/domains\\t9G\\t/mnt/fast/domains\\n"\n' >/tmp/hkbin/zfs
cat >/tmp/hkbin/docker <<'X'
#!/bin/bash
echo "$*" >>/tmp/hkdocker
case "$DOCKER_FAIL:$1" in all:*) exit 1;; inspect:inspect) shift; /usr/bin/env PATH="${PATH#*:}" docker inspect "$1"; exit 1;; hang:ps) sleep 99;; esac
PATH=${PATH#*:} exec docker "$@"
X
printf '#!/bin/bash\nprintf "%%s|" "$@" >>/tmp/hknotify; echo >>/tmp/hknotify\n' >/usr/local/emhttp/webGui/scripts/notify; printf '#!/bin/bash\necho x >>/tmp/hkcron\n' >/usr/local/sbin/update_cron
chmod +x /tmp/hkbin/* /usr/local/emhttp/webGui/scripts/notify /usr/local/sbin/update_cron; export PATH=/tmp/hkbin:$PATH; rm -f /tmp/hknotify /tmp/hkdocker /tmp/hkcron
E="php -d error_reporting=E_ALL -d display_errors=1 $P/engine.php"; A=$(cat /tmp/hktest-anon)
$E check >/tmp/hkout; cat /tmp/hkout
has() { ok "listed: $1" "grep -qF -- '$2' /tmp/hkout"; }; no() { ok "not listed: $1" "! grep -qF -- '$2' /tmp/hkout"; }
ok "no PHP warnings" "! grep -qE 'Warning|Notice|Deprecated|Fatal' /tmp/hkout"
has "cron job of a deleted user script" '  Nightly Copy Old:'; no "existing user script with a space" '  Nightly Copy:'; has "weekly user script that is gone" '  Weekly Gone:'; no "disabled one" 'Off Gone'
has "script given to php" '  /usr/local/emhttp/plugins/gone/run.php:'; has "missing program after && and nice" '  /opt/missing:'; no "job that tests for its file" /opt/maybe; no "job on an unplugged disk" copy.sh; no "arguments" /nowhere; no "working jobs" /bin/true
ok "4 cron jobs" "grep -q '^Scheduled jobs: 4' /tmp/hkout"
ok "one share setting, case ignored" "grep -q '^Share settings: 1\$' /tmp/hkout && grep -q '  oldgames.cfg:.*ROM files' /tmp/hkout"
has "unused network" '  hktest-old: No container'; has "Compose network" 'Compose project "blog"'; no "used network" '  hktest-used:'; no "Docker's own networks" '  bridge:'
has "named volume" 'hktest-old [0B]: Named'; ok "unnamed volume" "grep -q '  $A .*Unnamed' /tmp/hkout"; no "volume of a stopped container" '  hktest-stopped'
ok "unused image once, both names, with size" "grep -qE '  hktest:old2?, hktest:old2? \[.*B\]' /tmp/hkout"; no "image of a stopped container" hktest:used; no "image of a running container" "  $IMG"
has "old appdata with its template" '  oldapp [0 KiB]: No container uses it. Belonged to the removed container of template my-oldapp.xml'; has "space in name" '  old app 2'; has "number as name" '  12 '
has "folder whose name starts another's" '  sensor ['; for n in webapp paused .hidden docker.img; do no "$n" "  $n"; done
has "tools named by a script or plugin" 'Left out, because something other than a container seems to use them: plugintool (some.tool.cfg), sensortool (user script sensor), toolplug (installed plugin of that name)'
ok "VM folders: only the unused two" "grep -q '^VM folders: 2' /tmp/hkout"; has "dataset" '  OldBox [96K]: No VM has this name or a disk in it. ZFS dataset fast/domains/OldBox'; has "dataset not mounted" '  Asleep [3G]'
ok "docker only ever read" "! grep -vE '^(ps -aq|inspect|network ls|volume ls|image ls|system df)' /tmp/hkdocker"

DOCKER_FAIL=all $E check >/tmp/hkout; ok "Docker not answering: says so, lists nothing" "[ \$(grep -c 'COULD NOT CHECK' /tmp/hkout) = 4 ] && ! grep -q hktest /tmp/hkout && ! grep -q oldapp /tmp/hkout && grep -q oldgames /tmp/hkout"
DOCKER_FAIL=inspect $E check >/tmp/hkout; ok "part of the containers: lists nothing" "[ \$(grep -c 'COULD NOT CHECK' /tmp/hkout) = 4 ] && ! grep -q hktest /tmp/hkout"
VIRSH_FAIL=1 $E check >/tmp/hkout; ok "libvirt not answering" "grep -q '^VM folders: COULD NOT' /tmp/hkout && ! grep -q OldBox /tmp/hkout"
sed -i 's#/mnt/fast/domains#/mnt/gone/domains#' /boot/config/domain.cfg; $E check >/tmp/hkout; ok "VM path on a missing pool, no such share: says so" "grep -q '^VM folders: COULD NOT CHECK. .*/mnt/gone/domains, does not exist' /tmp/hkout"
mkdir -p /mnt/user; ln -s /mnt/fast/domains /mnt/user/domains; $E check >/tmp/hkout; ok "VM path on a missing pool: found through the share" "grep -q '^VM folders: 2. .*Checked /mnt/user/domains instead' /tmp/hkout && grep -q '  OldBox \[96K\].*dataset fast' /tmp/hkout && ! grep -q '  Renamed' /tmp/hkout"
sed -i 's#/mnt/gone/domains#/mnt/fast/domains#' /boot/config/domain.cfg
sed -i 's/STARTED/STOPPED/' /var/local/emhttp/var.ini; $E check >/tmp/hkout; ok "array stopped: shares and folders not checked" "[ \$(grep -c 'not checked. The array is stopped' /tmp/hkout) = 3 ]"; sed -i 's/STOPPED/STARTED/' /var/local/emhttp/var.ini
sed -i 's/ENABLED="yes"/ENABLED="no"/' /boot/config/docker.cfg; $E check >/tmp/hkout; ok "Docker off: not checked" "[ \$(grep -c 'Docker is turned off' /tmp/hkout) = 4 ]"; sed -i 's/ENABLED="no"/ENABLED="yes"/' /boot/config/docker.cfg

# the page's actions
act() { php -r '$_SERVER["REQUEST_METHOD"]="POST"; parse_str($argv[1], $_POST); require "'$P'/action.php";' "$1"; }
act op=check >/tmp/hkhtml; ok "page lists and escapes" "grep -q oldgames.cfg /tmp/hkhtml && ! grep -q 'Kept on purpose' /tmp/hkhtml"
N=$(grep -oE '<b>[0-9]+' /tmp/hkhtml | tr -dc 0-9); act "op=keep&id=network:hktest-old" >/tmp/hkhtml; ok "keep: moved and not counted" "grep -q '<b>$((N-1)) left' /tmp/hkhtml && grep -q 'Kept on purpose' /tmp/hkhtml"
act "op=keep&id=network:madeup" >/tmp/o; ok "keep: only what is in the report" "grep -q 'no longer' /tmp/o && ! grep -q madeup $C/housekeeping.report/keep.json"
act "op=save&SCHEDULE=weekly&DAY=6&TIME=09:05&NOTIFY=new" >/tmp/o; K=$C/housekeeping.report/housekeeping.report
ok "schedule saved" "grep -q Saved /tmp/o && grep -q '^5 9 \* \* 6 /usr/bin/php $P/engine.php scheduled ' $K.cron && [ -s /tmp/hkcron ]"
act 'op=save&SCHEDULE=weekly&TIME=99:99' >/tmp/o; ok "bad time refused, old schedule stays" "grep -q 'time has to' /tmp/o && grep -q 09:05 $K.cfg"
act 'op=save&SCHEDULE=daily&DAY=1;reboot&TIME=9:05&NOTIFY="%0Ax' >/dev/null; ok "odd input cannot reach the cron line" "grep -q '^5 9 \* \* \* /usr' $K.cron && [ \$(wc -l <$K.cfg) = 4 ]"
act 'op=save&SCHEDULE=weekly&DAY=6&TIME=09:05&NOTIFY=new' >/dev/null
# notifications
$E scheduled; ok "first run notifies" "grep -q 'Housekeeping: $((N-1)) leftovers found|-d|4 jobs, .* $((N-1)) new since .*|-i|normal|' /tmp/hknotify"; cat /tmp/hknotify
$E scheduled; ok "nothing new: quiet" "[ \$(wc -l </tmp/hknotify) = 1 ]"
DOCKER_FAIL=all $E scheduled; ok "a failed check warns" "tail -1 /tmp/hknotify | grep -q 'Could not check: Docker networks, Docker volumes, Docker images, Appdata folders.|-i|warning'"
$E scheduled; ok "and is not new again afterwards" "[ \$(wc -l </tmp/hknotify) = 2 ]"
touch /boot/config/shares/another.cfg; $E scheduled; ok "something new notifies" "tail -1 /tmp/hknotify | grep -q ' 1 new since'"
act 'op=save&SCHEDULE=off' >/dev/null; ok "schedule off takes the cron file away" "[ ! -e $K.cron ]"
[ $F = 0 ] && echo "ALL OK"; exit $F
